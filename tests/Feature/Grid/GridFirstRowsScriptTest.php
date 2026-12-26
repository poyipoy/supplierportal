<?php

namespace Tests\Feature\Grid;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Tests\TestCase;

/**
 * A list page asks for its first rows from a small module of its own, before `app.js` starts.
 * A Vite hot file stands in for the asset build, so the test does not depend on public/build.
 */
class GridFirstRowsScriptTest extends TestCase
{
    use RefreshDatabase;

    private const SCRIPT = '/<script[^>]*resources\/js\/grid\/first-rows\.js[^>]*>/';

    private string $hotFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hotFile = storage_path('framework/testing/vite-first-rows.hot');
        File::ensureDirectoryExists(dirname($this->hotFile));
        File::put($this->hotFile, 'http://localhost:5173');
        Vite::useHotFile($this->hotFile);
    }

    protected function tearDown(): void
    {
        File::delete($this->hotFile);
        parent::tearDown();
    }

    /** @param  list<string>  $grids  attributes of each grid on the page */
    private function scripts(array $grids): array
    {
        $page = '';
        foreach ($grids as $index => $attributes) {
            $page .= '<x-ui.ag-grid id="grid'.$index.'" title="Orders" :columns="[]" table-key="purchasing.po" '.$attributes.' />';
        }
        preg_match_all(self::SCRIPT, Blade::render($page.'@stack(\'early-modules\')'), $matches);

        return $matches[0];
    }

    public function test_a_list_page_loads_the_module_once(): void
    {
        Vite::useCspNonce('page-nonce');

        $scripts = $this->scripts(['data-url="/grid"', 'data-url="/other"']);

        $this->assertCount(1, $scripts);
        $this->assertStringContainsString('type="module"', $scripts[0]);
        $this->assertStringContainsString('nonce="page-nonce"', $scripts[0]);
    }

    public function test_grids_without_an_early_request_do_not_load_it(): void
    {
        $this->assertSame([], $this->scripts([
            'data-url="/grid" mode="paginated"',
            'data-url="/grid" mode="infinite"',
            'data-url="/grid" variant="detail"',
            'data-url="/grid" :auto-load="false"',
            'data-url="/grid" :initial-rows="[]" :initial-pagination="[\'total\' => 0]"',
            'variant="detail" mode="local" :initial-rows="[]"',
        ]));
    }

    public function test_a_real_list_page_runs_it_before_the_app_and_other_pages_do_not_load_it(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]));

        $list = (string) $this->get(route('purchasing.purchase-orders.index'))->assertOk()->getContent();
        $early = strpos($list, 'resources/js/grid/first-rows.js');
        $app = strpos($list, 'resources/js/app.js');

        $this->assertIsInt($early);
        $this->assertIsInt($app);
        // Modules run in document order, so the rows are asked for before the app takes the browser's main thread.
        $this->assertLessThan($app, $early);
        $this->get(route('profile.edit'))->assertOk()->assertDontSee('resources/js/grid/first-rows.js', false);
    }
}
