<?php

use App\Jobs\GenerateDataExport;
use App\Models\Contact;
use App\Models\DataExport;
use App\Models\MailingList;
use App\Models\Organisation;
use App\Models\Suppression;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

function exportWorkspace(): array
{
    $owner = User::factory()->create();
    $organisation = Organisation::create(['name' => 'Export workspace']);
    $organisation->members()->attach($owner->id, ['role' => 'owner']);

    return [$owner, $organisation];
}

function exportContact(Organisation $organisation, string $email): Contact
{
    return Contact::create([
        'organisation_id' => $organisation->id,
        'email' => $email,
        'status' => 'active',
        'source' => 'Test fixture',
        'eligibility' => 'csv_import',
    ]);
}

it('queues a tenant-scoped selected contact export and shows status on the contacts page', function () {
    Queue::fake();
    [$owner, $organisation] = exportWorkspace();
    $contact = exportContact($organisation, 'person@example.test');
    $otherOrganisation = Organisation::create(['name' => 'Other workspace']);
    $otherContact = exportContact($otherOrganisation, 'other@example.test');

    $this->actingAs($owner)->post("/organisations/{$organisation->id}/contacts/exports", [
        'ids' => [$contact->id],
        'all_matching' => false,
        'rows_per_file' => 5000,
        'view' => 'active',
    ])->assertRedirect()->assertSessionHas('success');

    $export = DataExport::firstOrFail();
    expect($export->status)->toBe('queued')
        ->and($export->user_id)->toBe($owner->id)
        ->and($export->filters['ids'])->toBe([$contact->id]);
    Queue::assertPushed(GenerateDataExport::class, fn ($job) => $job->exportId === $export->id);

    $this->get("/organisations/{$organisation->id}/contacts")
        ->assertInertia(fn ($page) => $page->where('exports.0.id', $export->id)->where('exports.0.status', 'queued'));

    expect($otherContact->organisation_id)->not->toBe($organisation->id);
});

it('creates a ZIP with numbered formula-safe CSV parts and restricts downloads to the requesting user', function () {
    Storage::fake('local');
    [$owner, $organisation] = exportWorkspace();
    exportContact($organisation, 'first@example.test');
    exportContact($organisation, '=unsafe@example.test');
    $export = DataExport::create([
        'organisation_id' => $organisation->id,
        'user_id' => $owner->id,
        'source' => 'contacts',
        'filters' => ['all_matching' => true, 'ids' => [], 'max_id' => Contact::max('id'), 'view' => 'active'],
        'rows_per_file' => 1,
        'status' => 'queued',
        'file_name' => 'contacts-test.zip',
    ]);

    (new GenerateDataExport($export->id))->handle();
    $export->refresh();
    expect($export->status)->toBe('completed')
        ->and($export->total_rows)->toBe(2)
        ->and($export->processed_rows)->toBe(2)
        ->and($export->expires_at)->not->toBeNull();

    $zip = new ZipArchive;
    expect($zip->open(Storage::disk('local')->path($export->file_path)))->toBeTrue()
        ->and($zip->numFiles)->toBe(2)
        ->and($zip->getNameIndex(0))->toBe('contacts-001.csv')
        ->and($zip->getNameIndex(1))->toBe('contacts-002.csv')
        ->and($zip->getFromIndex(1))->toContain("'=unsafe@example.test");
    $zip->close();

    $collaborator = User::factory()->create();
    $organisation->members()->attach($collaborator->id, ['role' => 'campaign_manager']);
    $this->actingAs($collaborator)->get("/organisations/{$organisation->id}/exports/{$export->id}/download")->assertNotFound();
    $this->actingAs($owner)->get("/organisations/{$organisation->id}/exports/{$export->id}/download")
        ->assertOk()
        ->assertHeader('content-type', 'application/zip');
});

it('rejects export requests that reference contacts outside the workspace', function () {
    Queue::fake();
    [$owner, $organisation] = exportWorkspace();
    $otherOrganisation = Organisation::create(['name' => 'Other workspace']);
    $contact = exportContact($otherOrganisation, 'other@example.test');

    $this->actingAs($owner)->post("/organisations/{$organisation->id}/contacts/exports", [
        'ids' => [$contact->id],
        'rows_per_file' => 10000,
    ])->assertNotFound();

    expect(DataExport::count())->toBe(0);
});

it('builds queued ZIP exports for list members and filtered suppressions', function () {
    Storage::fake('local');
    [$owner, $organisation] = exportWorkspace();
    $list = MailingList::create(['organisation_id' => $organisation->id, 'name' => 'Schools']);
    $member = exportContact($organisation, 'member@example.test');
    $nonMember = exportContact($organisation, 'outside@example.test');
    $list->contacts()->attach($member->id);
    Suppression::create(['organisation_id' => $organisation->id, 'email' => 'optout@example.test', 'reason' => 'unsubscribed']);
    Suppression::create(['organisation_id' => $organisation->id, 'email' => 'bounce@example.test', 'reason' => 'hard_bounce']);

    $listExport = DataExport::create([
        'organisation_id' => $organisation->id,
        'user_id' => $owner->id,
        'source' => 'mailing-list',
        'mailing_list_id' => $list->id,
        'filters' => ['all_matching' => true, 'ids' => [], 'max_id' => Contact::max('id'), 'list_name' => $list->name],
        'rows_per_file' => 10000,
        'status' => 'queued',
        'file_name' => 'list.zip',
    ]);
    $suppressionExport = DataExport::create([
        'organisation_id' => $organisation->id,
        'user_id' => $owner->id,
        'source' => 'suppressed-addresses',
        'filters' => ['reason' => 'unsubscribed', 'max_id' => Suppression::max('id')],
        'rows_per_file' => 10000,
        'status' => 'queued',
        'file_name' => 'suppressed.zip',
    ]);

    (new GenerateDataExport($listExport->id))->handle();
    (new GenerateDataExport($suppressionExport->id))->handle();

    $listZip = new ZipArchive;
    $listZip->open(Storage::disk('local')->path($listExport->fresh()->file_path));
    expect($listZip->getFromIndex(0))->toContain('member@example.test', 'Schools')->not->toContain($nonMember->email);
    $listZip->close();

    $suppressionZip = new ZipArchive;
    $suppressionZip->open(Storage::disk('local')->path($suppressionExport->fresh()->file_path));
    expect($suppressionZip->getFromIndex(0))->toContain('optout@example.test')->not->toContain('bounce@example.test');
    $suppressionZip->close();
});
