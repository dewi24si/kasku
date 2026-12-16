<?php

namespace Tests\Feature\Admin;

use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\BuildsTeamProject;
use Tests\TestCase;

/**
 * Ikon Lucide di Halaman Admin. Halaman ini dibuka dari Profil lewat wire:navigate, yang mengganti
 * isi <body> tanpa memuat ulang script, jadi app.js harus merender ulang ikon pada livewire:navigated.
 */
class AdminPageIconsTest extends TestCase
{
    use BuildsTeamProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildTeamProject();
    }

    public function test_icons_are_rendered_again_after_wire_navigate(): void
    {
        $script = $this->appScript();

        $this->assertMatchesRegularExpression(
            "/addEventListener\\(\\s*'livewire:navigated'\\s*,\\s*refreshPage\\s*\\)/",
            $script,
            'app.js harus memanggil refreshPage() (createIcons) setelah wire:navigate.',
        );
        $this->assertMatchesRegularExpression('/function refreshPage\(\)\s*\{\s*createIcons\(\{ icons \}\);/', $script);
    }

    public function test_admin_link_on_profile_uses_wire_navigate(): void
    {
        $this->actingAs($this->admin)->get(route('profil'))
            ->assertOk()
            ->assertSee('href="'.route('admin.proyek').'" wire:navigate', false);
    }

    public function test_every_icon_on_the_admin_list_page_is_registered(): void
    {
        Project::factory()->create(['name' => 'Proyek arsip', 'is_team' => true, 'is_active' => false]);

        $html = $this->actingAs($this->admin)->get(route('admin.proyek'))->assertOk()->getContent();

        $this->assertIconsRegistered($html, ['wallet', 'log-out', 'message-circle', 'user-round', 'shield-check', 'plus', 'users', 'pencil', 'archive', 'archive-arrow-up']);
    }

    public function test_every_icon_on_the_admin_project_detail_page_is_registered(): void
    {
        $html = $this->actingAs($this->admin)->get(route('admin.proyek.detail', $this->teamProject))->assertOk()->getContent();

        $this->assertIconsRegistered($html, ['wallet', 'log-out', 'chevron-left', 'file-spreadsheet', 'receipt', 'users', 'user-plus', 'user-minus']);
    }

    public function test_profile_is_the_active_dock_item_on_admin_pages(): void
    {
        foreach ([route('admin.proyek'), route('admin.proyek.detail', $this->teamProject)] as $url) {
            $dock = $this->dockHtml($this->actingAs($this->admin)->get($url)->getContent());

            $this->assertMatchesRegularExpression('/<a\s+href="'.preg_quote(route('profil'), '/').'"[^>]*aria-current="page"/', $dock, $url);
            $this->assertSame(1, substr_count($dock, 'aria-current="page"'), $url);
        }
    }

    public function test_detail_page_amounts_can_wrap_on_small_screens(): void
    {
        $html = $this->actingAs($this->admin)->get(route('admin.proyek.detail', $this->teamProject))->getContent();

        // Di 375px total ditumpuk satu per baris (tiga kolom baru mulai sm), dan rincian per anggota bisa wrap.
        $this->assertMatchesRegularExpression('/class="grid grid-cols-1 [^"]*sm:grid-cols-3[^"]*" data-team-totals/', $html);
        $this->assertMatchesRegularExpression('/class="[^"]*flex-wrap[^"]*" data-member-breakdown/', $html);
    }

    /**
     * @param  array<int, string>  $expected  ikon yang pasti ada di halaman
     */
    private function assertIconsRegistered(string $html, array $expected): void
    {
        preg_match_all('/data-lucide="([a-z0-9-]+)"/', $html, $matches);
        $used = array_values(array_unique($matches[1]));
        $registered = $this->registeredIcons();

        foreach ($expected as $name) {
            $this->assertContains($name, $used, "Ikon {$name} seharusnya ada di halaman.");
        }

        // createIcons() mencari nama PascalCase di objek icons; nama yang tidak diimpor tidak tampil sama sekali.
        $missing = array_filter($used, fn (string $name): bool => ! in_array(Str::studly($name), $registered, true));

        $this->assertSame([], array_values($missing), 'Ikon belum diimpor di resources/js/app.js.');
    }

    /**
     * @return array<int, string>
     */
    private function registeredIcons(): array
    {
        preg_match('/import\s*\{([^}]*)\}\s*from\s*\'lucide\'/', $this->appScript(), $match);

        return array_values(array_filter(array_map('trim', explode(',', $match[1] ?? ''))));
    }

    private function dockHtml(string $html): string
    {
        preg_match('/<nav class="dock[\s\S]*?<\/nav>/', $html, $match);

        return $match[0] ?? '';
    }

    private function appScript(): string
    {
        return (string) file_get_contents(resource_path('js/app.js'));
    }
}
