<?php

use App\Jobs\ProcessContactImport;
use App\Jobs\ProcessSuppressionImport;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\ContactImport;
use App\Models\EligibilityRecord;
use App\Models\ImportRow;
use App\Models\MailingList;
use App\Models\Segment;
use App\Models\Suppression;
use App\Models\SuppressionImport;
use App\Models\User;
use App\Services\AudienceService;
use App\Services\CsvImportService;
use App\Services\EligibilityService;
use App\Services\SuppressionImportService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

function contactFor($o, string $email = 'person@example.test'): Contact
{
    return Contact::create(['organisation_id' => $o->id, 'email' => $email, 'status' => 'active', 'source' => 'Test', 'eligibility' => 'unknown']);
}
it('normalises tenant-local emails and prevents duplicate records without global deduplication', function () {
    $u = User::factory()->create();
    $o = workspaceFor($u);
    $b = workspaceFor($u);
    $this->actingAs($u);
    $d = ['email' => 'Person@Example.test', 'source' => 'Manual', 'status' => 'active'];
    $this->post("/organisations/$o->id/contacts", $d)->assertRedirect();
    $this->post("/organisations/$o->id/contacts", $d)->assertSessionHasErrors('email');
    $this->post("/organisations/$b->id/contacts", $d)->assertRedirect();
    expect(Contact::count())->toBe(2);
    expect(Contact::first()->email)->toBe('person@example.test');
});
it('keeps stored contacts ineligible until documented evidence and enforces persistent suppression', function () {
    $u = User::factory()->create();
    $o = workspaceFor($u);
    $c = contactFor($o);
    $s = app(EligibilityService::class);
    expect($s->eligible($c))->toBeFalse();
    $this->actingAs($u)->post("/organisations/$o->id/contacts/$c->id/eligibility", ['basis' => 'consent', 'method' => 'Signup', 'evidence' => 'Explicit email consent recorded on signup', 'recorded_at' => now()->subMinute()->toISOString()])->assertRedirect();
    expect($s->eligible($c))->toBeTrue();
    $s->suppress($c, 'unsubscribed');
    expect($s->eligible($c))->toBeFalse();
    $this->post("/organisations/$o->id/contacts/$c->id/eligibility", ['basis' => 'consent', 'method' => 'Signup', 'evidence' => 'Attempt to overwrite suppression', 'recorded_at' => now()->subMinute()->toISOString()])->assertSessionHasErrors('basis');
});
it('searches all contacts and streams formula-safe selected or filtered CSV exports', function () {
    $user = User::factory()->create();
    $organisation = workspaceFor($user);
    $matching = contactFor($organisation, 'search@example.test');
    $matching->update(['first_name' => 'Ada', 'source' => '=IMPORT']);
    contactFor($organisation, 'other@example.test');
    $this->actingAs($user)
        ->get("/organisations/$organisation->id/contacts?search=Ada")
        ->assertInertia(fn ($page) => $page->component('contacts')->where('contacts.total', 1)->where('contacts.data.0.email', 'search@example.test'));

    $response = $this->get("/organisations/$organisation->id/contacts/export?all_matching=1&search=Ada")->assertOk();
    expect($response->streamedContent())->toContain('search@example.test', "'=IMPORT")
        ->and($response->streamedContent())->not->toContain('other@example.test');
});
it('allows a new recorded consent after unsubscribe for one list and preserves unsubscribe history', function () {
    $user = User::factory()->create();
    $organisation = workspaceFor($user);
    $contact = contactFor($organisation, 'returning@example.test');
    $listA = MailingList::create(['organisation_id' => $organisation->id, 'name' => 'Requested list']);
    $listB = MailingList::create(['organisation_id' => $organisation->id, 'name' => 'Other list']);
    app(EligibilityService::class)->suppress($contact, 'unsubscribed', 'Previous unsubscribe');

    $this->actingAs($user)->post("/organisations/$organisation->id/contacts/$contact->id/resubscribe", [
        'mailing_list_id' => $listA->id,
        'evidence' => 'Contact requested to receive this list again on 4 December.',
        'method' => 'Email request received',
        'confirmed' => true,
    ])->assertRedirect();

    expect(app(EligibilityService::class)->eligibleForAudience($contact->fresh(), 'list', $listA->id))->toBeTrue()
        ->and(app(EligibilityService::class)->eligibleForAudience($contact->fresh(), 'list', $listB->id))->toBeFalse()
        ->and(app(EligibilityService::class)->eligible($contact->fresh()))->toBeFalse()
        ->and(Suppression::where('organisation_id', $organisation->id)->where('email', $contact->email)->exists())->toBeFalse()
        ->and(AuditLog::where('action', 'contact.resubscribed_to_list')->where('organisation_id', $organisation->id)->whereJsonContains('metadata->previous_reason', 'unsubscribed')->exists())->toBeTrue()
        ->and(EligibilityRecord::where('contact_id', $contact->id)->where('mailing_list_id', $listA->id)->where('basis', 'consent')->exists())->toBeTrue();
});
it('does not allow resubscribe to reverse a hard bounce or complaint', function () {
    $user = User::factory()->create();
    $organisation = workspaceFor($user);
    $contact = contactFor($organisation, 'blocked@example.test');
    $list = MailingList::create(['organisation_id' => $organisation->id, 'name' => 'Newsletter']);
    app(EligibilityService::class)->suppress($contact, 'hard_bounce', 'Permanent bounce');

    $this->actingAs($user)->post("/organisations/$organisation->id/contacts/$contact->id/resubscribe", [
        'mailing_list_id' => $list->id,
        'evidence' => 'Contact requested to receive this list again on 4 December.',
        'method' => 'Email request received',
        'confirmed' => true,
    ])->assertSessionHasErrors('mailing_list_id');

    expect(app(EligibilityService::class)->eligibleForAudience($contact, 'list', $list->id))->toBeFalse()
        ->and(EligibilityRecord::where('contact_id', $contact->id)->exists())->toBeFalse();
});
it('searches suppression records globally and exports filtered addresses safely', function () {
    $user = User::factory()->create();
    $organisation = workspaceFor($user);
    $contact = contactFor($organisation, 'unsubscribed@example.test');
    app(EligibilityService::class)->suppress($contact, 'unsubscribed', '=external note');

    $this->actingAs($user)
        ->get("/organisations/$organisation->id/suppressions?search=unsubscribed%40example.test")
        ->assertInertia(fn ($page) => $page->component('suppressions')->where('suppressions.total', 1)->where('suppressions.data.0.email', 'unsubscribed@example.test'));
    $response = $this->get("/organisations/$organisation->id/suppressions/export?search=unsubscribed%40example.test")->assertOk();
    expect($response->streamedContent())->toContain("'=external note");
});
it('searches, exports and removes members from a mailing list without deleting contact records', function () {
    $user = User::factory()->create();
    $organisation = workspaceFor($user);
    $list = MailingList::create(['organisation_id' => $organisation->id, 'name' => 'Schools']);
    $first = contactFor($organisation, 'first-school@example.test');
    $second = contactFor($organisation, 'second-school@example.test');
    $other = contactFor($organisation, 'other@example.test');
    $first->update(['first_name' => 'School One']);
    $second->update(['first_name' => 'School Two']);
    $list->contacts()->attach([$first->id, $second->id, $other->id]);

    $base = "/organisations/$organisation->id/lists/$list->id";
    $this->actingAs($user)->get($base.'?contacts_view=members&search=School')
        ->assertInertia(fn ($page) => $page->component('list-detail')->where('contacts.total', 2));
    $export = $this->get($base.'/export?all_matching=1&search=School')->assertOk()->streamedContent();
    expect($export)->toContain('first-school@example.test', 'second-school@example.test')->not->toContain('other@example.test');

    $this->post($base.'/members', ['all_matching' => true, 'search' => 'School', 'action' => 'remove'])->assertRedirect();
    expect($list->contacts()->count())->toBe(1)
        ->and(Contact::where('organisation_id', $organisation->id)->count())->toBe(3)
        ->and($list->contacts()->whereKey($other->id)->exists())->toBeTrue();
});
it('isolates contact views writes lists imports and segments from other tenants and viewers', function () {
    $u = User::factory()->create();
    $v = User::factory()->create();
    $a = workspaceFor($u);
    $b = workspaceFor($v);
    $c = contactFor($b);
    $l = MailingList::create(['organisation_id' => $a->id, 'name' => 'A']);
    $this->actingAs($u)->get("/organisations/$a->id/contacts/$c->id")->assertNotFound();
    $this->get("/organisations/$b->id/contacts")->assertForbidden();
    $this->post("/organisations/$a->id/lists/$l->id/members", ['ids' => [$c->id], 'action' => 'add'])->assertNotFound();
    $a->members()->attach($v->id, ['role' => 'viewer']);
    $this->actingAs($v)->post("/organisations/$a->id/contacts", ['email' => 'new@example.test'])->assertForbidden();
    $this->get("/organisations/$a->id/contacts/export?all_matching=1")->assertForbidden();
});
it('evaluates structured segments within a tenant and list membership does not restore suppression', function () {
    $u = User::factory()->create();
    $o = workspaceFor($u);
    $c = contactFor($o);
    $l = MailingList::create(['organisation_id' => $o->id, 'name' => 'Test']);
    $l->contacts()->attach($c->id);
    app(EligibilityService::class)->suppress($c, 'complaint');
    $s = Segment::create(['organisation_id' => $o->id, 'name' => 'Source', 'rules' => [['field' => 'source', 'value' => 'Test']]]);
    expect(app(AudienceService::class)->query($o->id, 'segment', $s->id)->count())->toBe(1);
    expect(app(AudienceService::class)->query($o->id, 'list', $l->id, true)->count())->toBe(0);
    $this->actingAs($u)->post("/organisations/$o->id/segments", ['name' => 'Unsafe', 'rules' => [['field' => 'raw_sql', 'value' => '1=1']]])->assertSessionHasErrors();
});

it('evaluates dynamic segment date boundaries inclusively', function () {
    $user = User::factory()->create();
    $organisation = workspaceFor($user);
    $oldContact = contactFor($organisation, 'older@example.test');
    $oldContact->forceFill(['created_at' => now()->subDays(2)])->saveQuietly();
    $newContact = contactFor($organisation, 'newer@example.test');
    $newContact->forceFill(['created_at' => now()])->saveQuietly();
    $segment = Segment::create([
        'organisation_id' => $organisation->id,
        'name' => 'Created today',
        'rules' => [
            ['field' => 'created_after', 'value' => now()->toDateString()],
            ['field' => 'created_before', 'value' => now()->toDateString()],
        ],
    ]);

    expect(app(AudienceService::class)->query($organisation->id, 'segment', $segment->id)->pluck('id')->all())
        ->toBe([$newContact->id]);
});

it('imports through a queued mapping workflow with validation duplicates and retry idempotency', function () {
    Storage::fake();
    Queue::fake();
    $u = User::factory()->create();
    $o = workspaceFor($u);
    contactFor($o, 'existing@example.test');
    $list = MailingList::create(['organisation_id' => $o->id, 'name' => 'Imported contacts']);
    $this->actingAs($u)->post("/organisations/$o->id/imports", ['source' => 'Upload', 'mailing_list_id' => $list->id, 'file' => UploadedFile::fake()->createWithContent('contacts.csv', "email,first_name\nnew@example.test,New\nexisting@example.test,Existing\ninvalid,Bad\n")])->assertRedirect();
    $i = ContactImport::first();
    $this->post("/organisations/$o->id/imports/$i->id/start", ['mailing_list_id' => $list->id, 'confirm_import' => true, 'mapping' => ['email' => 0, 'first_name' => 1]])->assertRedirect();
    Queue::assertPushed(ProcessContactImport::class);
    app(CsvImportService::class)->process($i->fresh());
    $i->refresh();
    expect($i->successful)->toBe(2);
    expect($i->rejected)->toBe(1);
    expect(DB::table('notifications')->where('notifiable_id', $u->id)->where('event_key', "contact-import.completed:$i->id")->exists())->toBeTrue();
    expect(Contact::count())->toBe(2);
    $existing = Contact::where('email', 'existing@example.test')->first();
    expect($list->contacts()->where('contacts.id', $existing->id)->exists())->toBeTrue();
    $new = Contact::where('email', 'new@example.test')->first();
    expect($new->eligibility)->toBe('csv_import');
    expect(app(EligibilityService::class)->eligible($new))->toBeTrue();
    $record = EligibilityRecord::where('contact_id', $new->id)->sole();
    expect($record->user_id)->toBe($u->id);
    expect($record->metadata['import_id'])->toBe($i->id);
    expect($record->basis)->toBe('csv_import');
    expect(app(EligibilityService::class)->eligible(Contact::where('email', 'existing@example.test')->first()))->toBeFalse();
    $i->update(['status' => 'failed']);
    app(CsvImportService::class)->process($i->fresh());
    expect(EligibilityRecord::where('contact_id', $new->id)->count())->toBe(1);
    expect(ImportRow::count())->toBe(3);
    expect(Contact::count())->toBe(2);
});

it('never restores suppressed addresses through CSV import and keeps eligibility tenant scoped', function () {
    Storage::fake();
    $u = User::factory()->create();
    $o = workspaceFor($u);
    $other = workspaceFor($u);
    $list = MailingList::create(['organisation_id' => $o->id, 'name' => 'Existing list']);
    $otherList = MailingList::create(['organisation_id' => $other->id, 'name' => 'Other list']);
    foreach (['unsubscribed', 'hard_bounce', 'complaint', 'administratively_blocked'] as $reason) {
        Suppression::create(['organisation_id' => $o->id, 'email' => $reason.'@example.test', 'reason' => $reason]);
    }
    $path = 'imports/policy.csv';
    Storage::put($path, "email\nunsubscribed@example.test\nhard_bounce@example.test\ncomplaint@example.test\nadministratively_blocked@example.test\nnew@example.test\n");
    $import = ContactImport::create(['organisation_id' => $o->id, 'mailing_list_id' => $list->id, 'user_id' => $u->id, 'path' => $path, 'source' => 'User CSV', 'headers' => ['email'], 'mapping' => ['email' => 0], 'status' => 'queued', 'total' => 5]);
    app(CsvImportService::class)->process($import);
    expect($import->fresh()->successful)->toBe(5);
    expect(app(EligibilityService::class)->query($o->id)->pluck('email')->all())->toBe(['new@example.test']);
    foreach (['unsubscribed', 'hard_bounce', 'complaint', 'administratively_blocked'] as $reason) {
        expect(Contact::where('organisation_id', $o->id)->where('email', $reason.'@example.test')->value('eligibility'))->toBe($reason);
    }
    expect(EligibilityRecord::where('organisation_id', $o->id)->count())->toBe(1);
    $importB = ContactImport::create(['organisation_id' => $other->id, 'mailing_list_id' => $otherList->id, 'user_id' => $u->id, 'path' => $path, 'source' => 'Other company CSV', 'headers' => ['email'], 'mapping' => ['email' => 0], 'status' => 'queued', 'total' => 5]);
    app(CsvImportService::class)->process($importB);
    expect(app(EligibilityService::class)->query($other->id)->count())->toBe(5);
    $new = Contact::where('organisation_id', $o->id)->where('email', 'new@example.test')->firstOrFail();
    app(EligibilityService::class)->suppress($new, 'unsubscribed');
    expect(app(EligibilityService::class)->eligible($new))->toBeFalse();
});

it('imports legacy unsubscribes as company-wide suppression without creating contacts and is idempotent', function () {
    Storage::fake();
    Queue::fake();
    $user = User::factory()->create();
    $organisation = workspaceFor($user);
    $otherOrganisation = workspaceFor($user);
    Suppression::create([
        'organisation_id' => $organisation->id,
        'email' => 'already@example.test',
        'reason' => 'hard_bounce',
        'evidence' => 'Previously reported as a hard bounce.',
    ]);
    $contact = contactFor($organisation, 'known@example.test');
    app(EligibilityService::class)->record($contact, [
        'basis' => 'consent',
        'evidence' => 'Contact consented through the company signup form.',
        'method' => 'Website form',
        'recorded_at' => now()->subDay(),
    ]);
    $otherContact = contactFor($otherOrganisation, 'known@example.test');
    app(EligibilityService::class)->record($otherContact, [
        'basis' => 'consent',
        'evidence' => 'Separate company consent record.',
        'method' => 'Website form',
        'recorded_at' => now()->subDay(),
    ]);

    $this->actingAs($user)->post("/organisations/$organisation->id/suppressions/imports", [
        'source' => 'Historical client unsubscribe list',
        'evidence' => 'Exported from previous email service.',
        'file' => UploadedFile::fake()->createWithContent('unsubscribes.csv', "Email address,Date\nKnown@Example.test,2024-01-01\nold@example.test,2023-06-12\nOLD@example.test,2023-06-12\nalready@example.test,2022-01-01\nnot-an-email,2023-06-12\n"),
    ])->assertRedirect();

    $import = SuppressionImport::sole();
    $this->post("/organisations/$organisation->id/suppressions/imports/$import->id/start", ['email_column' => 0])->assertRedirect();
    Queue::assertPushed(ProcessSuppressionImport::class);
    app(SuppressionImportService::class)->process($import->fresh());

    $import->refresh();
    expect($import->status)->toBe('completed')
        ->and($import->added)->toBe(2)
        ->and($import->existing)->toBe(2)
        ->and($import->rejected)->toBe(1)
        ->and(Contact::where('organisation_id', $organisation->id)->count())->toBe(1)
        ->and(Suppression::where('organisation_id', $organisation->id)->pluck('email')->all())->toBe(['already@example.test', 'known@example.test', 'old@example.test'])
        ->and(Suppression::where('organisation_id', $organisation->id)->where('email', 'already@example.test')->value('reason'))->toBe('hard_bounce')
        ->and(app(EligibilityService::class)->eligible($contact->fresh()))->toBeFalse()
        ->and(app(EligibilityService::class)->eligible($otherContact->fresh()))->toBeTrue();

    Storage::put('imports/active-contacts.csv', "email\nold@example.test\n");
    $contactImport = ContactImport::create([
        'organisation_id' => $organisation->id,
        'mailing_list_id' => MailingList::create(['organisation_id' => $organisation->id, 'name' => 'Active contacts'])->id,
        'user_id' => $user->id,
        'path' => 'imports/active-contacts.csv',
        'source' => 'Active contact list',
        'headers' => ['email'],
        'mapping' => ['email' => 0],
        'status' => 'queued',
        'total' => 1,
    ]);
    app(CsvImportService::class)->process($contactImport);
    $laterImportedContact = Contact::where('organisation_id', $organisation->id)->where('email', 'old@example.test')->firstOrFail();
    expect($laterImportedContact->eligibility)->toBe('unsubscribed')
        ->and(app(EligibilityService::class)->eligible($laterImportedContact))->toBeFalse();

    $import->update(['status' => 'failed']);
    app(SuppressionImportService::class)->process($import->fresh());
    expect(Suppression::where('organisation_id', $organisation->id)->count())->toBe(3)
        ->and($import->fresh()->added)->toBe(2)
        ->and($import->fresh()->processed)->toBe(5);
});

it('keeps suppression import views and files scoped to the company', function () {
    Storage::fake();
    $owner = User::factory()->create();
    $outsider = User::factory()->create();
    $organisation = workspaceFor($owner);
    $otherOrganisation = workspaceFor($outsider);
    $this->actingAs($owner)->post("/organisations/$organisation->id/suppressions/imports", [
        'source' => 'Historic unsubscribe file',
        'file' => UploadedFile::fake()->createWithContent('unsubscribes.csv', "email\nstop@example.test\n"),
    ])->assertRedirect();
    $import = SuppressionImport::sole();

    $this->actingAs($outsider)->get("/organisations/$organisation->id/suppressions")->assertForbidden();
    $this->get("/organisations/$otherOrganisation->id/suppressions/imports/$import->id")->assertNotFound();
    $this->get("/organisations/$otherOrganisation->id/suppressions/imports/$import->id/errors")->assertNotFound();
});
