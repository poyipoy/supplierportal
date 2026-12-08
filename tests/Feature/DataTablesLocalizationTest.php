<?php

namespace Tests\Feature;

use App\Support\JsTranslations;
use Tests\TestCase;

class DataTablesLocalizationTest extends TestCase
{
    public function test_both_locales_keep_blade_processing_fallback_while_js_payload_omits_legacy_datatables_keys(): void
    {
        foreach (['en' => 'Processing...', 'id' => 'Memproses...'] as $locale => $processingLabel) {
            app()->setLocale($locale);
            JsTranslations::resetCache();
            $this->assertSame($processingLabel, __('datatables.processing'));

            $payload = JsTranslations::payload();
            $this->assertSame($locale, $payload['locale']);
            foreach (array_keys($payload['messages']) as $key) {
                $this->assertFalse(
                    str_starts_with($key, 'datatables.'),
                    "Global JsTranslations payload must omit retired datatables.* key [{$key}]"
                );
            }
        }
    }

    public function test_notification_badge_accessible_name_includes_the_visible_count_in_each_locale(): void
    {
        foreach ([
            'en' => ['Notifications', '1 unread notification', '2 unread notifications'],
            'id' => ['Notifikasi', '1 notifikasi belum dibaca', '2 notifikasi belum dibaca'],
        ] as $locale => [$buttonLabel, $one, $many]) {
            $this->assertSame($buttonLabel, trans('js.notification.button_label', [], $locale));
            $this->assertSame($one, trans('js.notification.unread_one', ['count' => 1], $locale));
            $this->assertSame($many, trans('js.notification.unread_many', ['count' => 2], $locale));
        }

        $navbar = file_get_contents(resource_path('views/partials/navbar.blade.php'));
        $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));
        $this->assertStringContainsString('aria-hidden="true" data-locale-ignore>{{ $initNotifCount }}</span>', $navbar);
        $this->assertStringContainsString("window.AdasiI18n.choice('js.notification.unread_count'", $layout);
    }

    public function test_synchronous_trusted_bootstrap_precedes_vite_and_classic_consumers(): void
    {
        foreach (['app', 'auth', 'guest'] as $layout) {
            $source = file_get_contents(resource_path('views/layouts/'.$layout.'.blade.php'));
            $this->assertLessThan(strpos($source, '@vite'), strpos($source, "@include('partials.i18n-bootstrap')"));
        }
        $source = file_get_contents(resource_path('views/layouts/app.blade.php'));
        $this->assertStringNotContainsString('window.AdasiDataTable', $source);
        $this->assertStringNotContainsString('.dt-search', $source);
        $this->assertStringNotContainsString('cdn.datatables.net', $source);
        $this->assertStringContainsString('window.AdasiPreferences = Object.freeze({', $source);
        $this->assertStringContainsString('pageSize: Number(preferences.pageSize)', $source);
    }
}
