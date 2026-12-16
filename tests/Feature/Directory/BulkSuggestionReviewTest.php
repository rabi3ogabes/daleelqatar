<?php

namespace Tests\Feature\Directory;

use App\Models\AuditLog;
use App\Models\Business;
use App\Models\BusinessSuggestion;
use App\Support\Permissions;
use Tests\TestCase;

class BulkSuggestionReviewTest extends TestCase
{
    private function suggestion(string $name, array $fields, array $business = [], array $attributes = []): BusinessSuggestion
    {
        $listing = Business::factory()->published()->create(array_merge([
            'name_en' => $name, 'name_ar' => '', 'phone' => null, 'whatsapp' => null, 'website' => null, 'description_en' => null, 'latitude' => null, 'longitude' => null,
            'is_demo' => false, 'owner_id' => null,
        ], $business));

        return BusinessSuggestion::query()->create(array_merge([
            'business_id' => $listing->id,
            'status' => 'pending',
            'match_confidence' => 90,
            'fields' => $fields,
        ], $attributes));
    }

    private function field(mixed $value, string $confidence = 'high', string $source = 'google', array $extra = []): array
    {
        return ['value' => $value, 'source' => $source, 'confidence' => $confidence] + $extra;
    }

    private function review(array $payload)
    {
        return $this->actingAs($this->makeUser(Permissions::ADMIN))->postJson('/en/admin/enrichment/review', $payload);
    }

    public function test_the_review_tab_shows_each_suggested_value(): void
    {
        $this->suggestion('Blue Sky Trading', [
            'phone' => $this->field('+974 4444 1234'),
            'location' => $this->field(['lat' => 25.2854, 'lng' => 51.531]),
            'description_en' => $this->field('Trading company in Doha.', 'medium', 'ai'),
        ]);
        $this->suggestion('Pearl Bakery', ['website' => $this->field('https://pearlbakery.qa')]);
        $admin = $this->makeUser(Permissions::ADMIN);

        $this->actingAs($admin)->get('/en/admin/enrichment?tab=pending')->assertOk()
            ->assertSee('Blue Sky Trading')->assertSee('+974 4444 1234')->assertSee('25.2854, 51.531')
            ->assertSee('Trading company in Doha.')->assertSee('Pearl Bakery')->assertSee(__('enrichment.bulk_review.kinds', [], 'en'));
        $this->actingAs($admin)->get('/en/admin/enrichment?tab=pending&field=website')->assertOk()->assertSee('Pearl Bakery')->assertDontSee('Blue Sky Trading');
        $this->actingAs($admin)->get('/en/admin/enrichment?tab=pending&source=ai')->assertOk()->assertSee('Blue Sky Trading')->assertDontSee('Pearl Bakery');
        $this->actingAs($admin)->get('/en/admin/enrichment?tab=pending&q=pearl')->assertOk()->assertSee('Pearl Bakery')->assertDontSee('Blue Sky Trading');
        $this->actingAs($admin)->get('/admin/enrichment?tab=pending')->assertOk()->assertSee(__('enrichment.bulk_review.kinds', [], 'ar'));
    }

    public function test_arabic_names_are_reviewed_here_and_the_old_tab_link_still_works(): void
    {
        $named = $this->suggestion('Pearl Pharmacy', [
            'name_ar' => $this->field('صيدلية اللؤلؤة', 'medium', 'ai'),
            'phone' => $this->field('+974 4444 1234'),
        ]);
        $other = $this->suggestion('Blue Sky Trading', ['phone' => $this->field('+974 4444 5678')]);
        $admin = $this->makeUser(Permissions::ADMIN);

        $this->actingAs($admin)->get('/en/admin/enrichment?tab=names')->assertRedirect(route('admin.enrichment.index', ['tab' => 'pending', 'field' => 'name_ar']));
        $this->actingAs($admin)->get('/en/admin/enrichment?tab=pending&field=name_ar')->assertOk()
            ->assertSee('Pearl Pharmacy')->assertDontSee('Blue Sky Trading')->assertDontSee('tab=names');

        // Suggested Arabic names (medium confidence from the AI), every match, names only.
        $this->review(['action' => 'approve', 'mode' => 'all', 'kinds' => ['name_ar'], 'confidence' => 'medium', 'field' => 'name_ar'])
            ->assertOk()->assertJson(['listings' => 1, 'fields' => 1, 'finished' => true]);

        $this->assertSame('صيدلية اللؤلؤة', $named->business->fresh()->name_ar);
        $this->assertNull($named->business->fresh()->phone, 'only the Arabic name was chosen');
        $this->assertSame(['phone'], array_keys($named->fresh()->fields));
        $this->assertSame('pending', $other->fresh()->status);
        $this->postJson('/en/admin/enrichment/names', [])->assertNotFound();
    }

    public function test_every_field_ticked_on_the_page_is_approved_whatever_its_confidence(): void
    {
        $a = $this->suggestion('Karak House', [
            'phone' => $this->field('+974 4444 2002', 'low'),
            'whatsapp' => $this->field('+974 5550 2002', 'low', 'inferred'),
            'location' => $this->field(['lat' => 25.1801, 'lng' => 51.6102]),
        ]);
        $b = $this->suggestion('Golden Fork', ['website' => $this->field('https://goldenfork.qa', 'medium', 'website')]);

        // "Tick every field on this page" sends each row with all its fields picked.
        $this->review(['action' => 'approve', 'mode' => 'ids', 'ids' => [$a->id, $b->id], 'picks' => [$a->id => ['phone', 'whatsapp', 'location'], $b->id => ['website']]])
            ->assertOk()->assertJson(['listings' => 2, 'fields' => 4, 'failed' => [], 'skipped' => []]);

        $this->assertSame('+974 4444 2002', $a->business->fresh()->phone);
        $this->assertSame('+974 5550 2002', $a->business->fresh()->whatsapp);
        $this->assertEquals(25.1801, (float) $a->business->fresh()->latitude);
        $this->assertSame('https://goldenfork.qa', $b->business->fresh()->website);
        $this->assertSame('applied', $a->fresh()->status);
        $this->assertSame('applied', $b->fresh()->status);
    }

    public function test_approving_ticked_fields_applies_them_and_keeps_the_rest_waiting(): void
    {
        $s = $this->suggestion('Blue Sky Trading', [
            'phone' => $this->field('+974 4444 1234'),
            'location' => $this->field(['lat' => 25.2854, 'lng' => 51.531]),
            'description_en' => $this->field('Trading company in Doha.', 'medium', 'ai'),
        ]);

        $this->review(['action' => 'approve', 'mode' => 'ids', 'ids' => [$s->id], 'picks' => [$s->id => ['phone', 'location']], 'edits' => [$s->id => ['phone' => '4444 9999']]])
            ->assertOk()->assertJson(['processed' => 1, 'listings' => 1, 'fields' => 2, 'failed' => [], 'skipped' => [], 'finished' => true]);

        $business = $s->business->fresh();
        $this->assertSame('+974 4444 9999', $business->phone, 'the edit wins and is normalised');
        $this->assertEqualsWithDelta(25.2854, $business->latitude, 0.00001);
        $this->assertSame('exact', $business->geo_precision);
        $this->assertNull($business->description_en, 'an unticked field is not applied');

        // Nothing is lost: the unticked field still waits, in the same suggestion.
        $s->refresh();
        $this->assertSame('pending', $s->status);
        $this->assertSame(['description_en'], array_keys($s->fields));
        $this->assertSame(['phone', 'location'], array_keys($s->applied_fields));
        $this->assertTrue(AuditLog::query()->where('action', 'enrichment.applied')->where('auditable_id', $business->id)->exists());

        // Approving the last field closes it.
        $this->review(['action' => 'approve', 'mode' => 'ids', 'ids' => [$s->id], 'picks' => [$s->id => ['description_en']]])->assertOk()->assertJson(['fields' => 1]);
        $this->assertSame('applied', $s->fresh()->status);
        $this->assertSame('Trading company in Doha.', $business->fresh()->description_en);
    }

    public function test_all_matching_takes_only_the_chosen_kinds_at_the_chosen_confidence(): void
    {
        $a = $this->suggestion('Alpha Co', [
            'phone' => $this->field('+974 4444 0001'),
            'website' => $this->field('https://alpha.qa', 'medium', 'website'),
            'whatsapp' => $this->field('+974 5555 0001', 'low', 'inferred', ['note' => 'mobile_maybe_whatsapp']),
        ]);
        $b = $this->suggestion('Beta Co', ['phone' => $this->field('+974 4444 0002')]);
        $left = $this->suggestion('Gamma Co', ['phone' => $this->field('+974 4444 0003')]);

        // Phones and websites, high confidence only, every waiting listing except Gamma.
        $this->review(['action' => 'approve', 'mode' => 'all', 'except' => [$left->id], 'kinds' => ['phone', 'website', 'whatsapp'], 'confidence' => 'high'])
            ->assertOk()->assertJson(['listings' => 2, 'fields' => 2, 'finished' => true]);

        $this->assertSame('+974 4444 0001', $a->business->fresh()->phone);
        $this->assertNull($a->business->fresh()->website, 'medium confidence is not taken at "high only"');
        $this->assertNull($a->business->fresh()->whatsapp, 'a low-confidence value is never taken in bulk');
        $this->assertSame(['website', 'whatsapp'], array_keys($a->fresh()->fields));
        $this->assertSame('+974 4444 0002', $b->business->fresh()->phone);
        $this->assertSame('pending', $left->fresh()->status);
        $this->assertNull($left->business->fresh()->phone);

        // At "high and medium" the website goes too; the low-confidence WhatsApp still never does.
        $this->review(['action' => 'approve', 'mode' => 'all', 'confidence' => 'medium', 'q' => 'Alpha'])->assertOk()->assertJson(['fields' => 1]);
        $this->assertSame('https://alpha.qa', $a->business->fresh()->website);
        $this->assertSame(['whatsapp'], array_keys($a->fresh()->fields));
        $this->assertNull($a->business->fresh()->whatsapp);
    }

    public function test_owner_managed_and_closed_listings_are_left_for_a_one_by_one_review(): void
    {
        $owned = $this->suggestion('Owned Co', ['phone' => $this->field('+974 4444 0010')], ['owner_id' => $this->makeUser()->id]);
        $closed = $this->suggestion('Closed Co', ['phone' => $this->field('+974 4444 0011')], [], ['match' => ['status' => 'CLOSED_PERMANENTLY']]);
        $ok = $this->suggestion('Open Co', ['phone' => $this->field('+974 4444 0012')]);

        $response = $this->review(['action' => 'approve', 'mode' => 'all'])->assertOk()->assertJson(['listings' => 1, 'fields' => 1]);
        $skipped = collect($response->json('skipped'))->pluck('reason', 'id');
        $this->assertSame('owner', $skipped[$owned->id]);
        $this->assertSame('closed', $skipped[$closed->id]);

        $this->assertNull($owned->business->fresh()->phone);
        $this->assertNull($closed->business->fresh()->phone);
        $this->assertSame('pending', $owned->fresh()->status);
        $this->assertSame('pending', $closed->fresh()->status);
        $this->assertSame('+974 4444 0012', $ok->business->fresh()->phone);
    }

    public function test_an_invalid_value_is_reported_and_the_valid_ones_still_apply(): void
    {
        $s = $this->suggestion('Delta Co', [
            'phone' => $this->field('+974 4444 0020'),
            'name_ar' => $this->field('شركة دلتا', 'medium', 'ai'),
        ]);

        $response = $this->review(['action' => 'approve', 'mode' => 'ids', 'ids' => [$s->id], 'picks' => [$s->id => ['phone', 'name_ar']], 'edits' => [$s->id => ['name_ar' => 'Delta Company']]])
            ->assertOk()->assertJson(['listings' => 1, 'fields' => 1]);
        $this->assertSame('name_ar', $response->json('failed.0.field'));
        $this->assertSame('+974 4444 0020', $s->business->fresh()->phone);
        $this->assertSame('', (string) $s->business->fresh()->name_ar);
        $this->assertSame(['name_ar'], array_keys($s->fresh()->fields), 'the failed field still waits');
    }

    public function test_rejecting_ticked_fields_keeps_the_others_and_closes_when_empty(): void
    {
        $s = $this->suggestion('Echo Co', [
            'phone' => $this->field('+974 4444 0030'),
            'website' => $this->field('https://echo.qa'),
        ]);

        $this->review(['action' => 'reject', 'mode' => 'ids', 'ids' => [$s->id], 'picks' => [$s->id => ['website']]])->assertOk()->assertJson(['fields' => 1]);
        $this->assertSame(['phone'], array_keys($s->fresh()->fields));
        $this->assertSame('pending', $s->fresh()->status);

        $this->review(['action' => 'approve', 'mode' => 'ids', 'ids' => [$s->id], 'picks' => [$s->id => ['phone']]])->assertOk();
        $this->assertSame('partial', $s->fresh()->status, 'one field approved, one rejected');
        $this->assertNull($s->business->fresh()->website);
    }

    public function test_a_row_already_reviewed_is_skipped_and_access_is_checked(): void
    {
        $s = $this->suggestion('Foxtrot Co', ['phone' => $this->field('+974 4444 0040')]);
        $s->forceFill(['status' => 'applied'])->save();

        $this->review(['action' => 'approve', 'mode' => 'ids', 'ids' => [$s->id], 'picks' => [$s->id => ['phone']]])->assertOk()->assertJson(['processed' => 0, 'fields' => 0]);
        $this->assertNull($s->business->fresh()->phone);

        $this->review(['action' => 'publish', 'mode' => 'all'])->assertUnprocessable();
        $this->review(['action' => 'approve', 'mode' => 'all', 'kinds' => ['not_a_field']])->assertUnprocessable();
        $this->actingAs($this->makeUser(Permissions::MODERATOR))->postJson('/en/admin/enrichment/review', ['action' => 'approve', 'mode' => 'all'])->assertForbidden();
    }
}
