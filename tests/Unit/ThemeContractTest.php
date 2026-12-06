<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use Hydra\Admin\AdminServiceProvider;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Holds the contract between a theme and the stylesheets that consume it in both
 * directions: no consuming sheet may name a colour of its own, and no sheet may
 * ask for a token no theme defines. Either mistake renders anyway, as an
 * unthemed literal or as an empty value the browser silently decides for itself,
 * which is precisely why it is worth a test.
 */
#[CoversNothing]
final class ThemeContractTest extends TestCase
{
    private const CSS = __DIR__ . '/../../public/css';

    /**
     * Whatever palettes are on disk: adding one must not mean editing a test.
     *
     * @return list<string>
     */
    private static function themeNames(): array
    {
        return array_map(
            static fn (string $file): string => basename($file, '.css'),
            glob(self::CSS . '/themes/*.css') ?: [],
        );
    }

    /**
     * Sheets that consume tokens rather than define them. admin.css is the
     * admin package's and is served by it, so the contract it is held to here
     * now spans two repositories: the themes are this application's, and the
     * sheet asking them for a token is not. That is the half worth testing
     * from this side, because a package upgrade can introduce a token no
     * palette here has ever heard of.
     */
    private const CONSUMERS = ['base.css', 'admin.css', 'app.css', 'player.css'];

    /**
     * Whatever player themes are on disk (P6e): each dresses the listener's
     * shell, answering the --player-* tokens player.css asks for.
     *
     * @return list<string>
     */
    private static function playerThemeNames(): array
    {
        return array_map(
            static fn (string $file): string => basename($file, '.css'),
            glob(self::CSS . '/player-themes/*.css') ?: [],
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function playerThemes(): iterable
    {
        foreach (self::playerThemeNames() as $theme) {
            yield $theme => [$theme];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function themes(): iterable
    {
        foreach (self::themeNames() as $theme) {
            yield $theme => [$theme];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function consumers(): iterable
    {
        foreach (self::CONSUMERS as $sheet) {
            yield $sheet => [$sheet];
        }
    }

    #[DataProvider('themes')]
    public function test_a_theme_defines_every_token_the_stylesheets_ask_for(string $theme): void
    {
        $defined = $this->defined($this->read("themes/{$theme}.css"));

        // base.css declares the proportions (fonts, scale, radii), which are
        // the design's and not a theme's, so they count as supplied too.
        $defined = [...$defined, ...$this->defined($this->read('base.css'))];
        // So do the shell's own measures, which player.css sets itself.
        $defined = [...$defined, ...$this->defined($this->read('player.css'))];

        // A player theme answers its own tokens; what it asks of a palette
        // in turn is held here, so a palette must answer that too.
        $used = array_filter($this->used(), static fn (string $token): bool => !str_starts_with($token, '--player-'));

        foreach (self::playerThemeNames() as $player) {
            $used = [...$used, ...$this->asked($this->read("player-themes/{$player}.css"))];
        }

        $missing = array_values(array_diff(array_unique($used), $defined));

        $this->assertSame([], $missing, "Theme \"{$theme}\" is missing: " . implode(', ', $missing));
    }

    #[DataProvider('playerThemes')]
    public function test_a_player_theme_answers_every_token_the_player_asks_for(string $theme): void
    {
        $css = $this->read("player-themes/{$theme}.css");
        $asked = array_filter($this->asked($this->read('player.css')), static fn (string $token): bool => str_starts_with($token, '--player-'));
        $missing = array_values(array_diff($asked, $this->defined($css)));

        $this->assertSame([], $missing, "Player theme \"{$theme}\" is missing: " . implode(', ', $missing));
        $this->assertStringContainsString("[data-player-theme=\"{$theme}\"]", $css, "Player theme \"{$theme}\" cannot be selected by name.");
    }

    #[DataProvider('consumers')]
    public function test_a_stylesheet_that_consumes_a_theme_names_no_colour_of_its_own(string $sheet): void
    {
        preg_match_all('~#[0-9a-fA-F]{3,8}\b|\brgba?\([^)]*\)~', $this->read($sheet), $matches);

        $this->assertSame([], $matches[0], "{$sheet} hardcodes a colour a theme cannot reach.");
    }

    public function test_the_default_theme_answers_a_document_that_names_none(): void
    {
        // The layout defaults the attribute, but a page that does not use it,
        // or a fragment rendered without a layout, still has to be readable.
        // :not() keeps the fallback from outranking a named palette.
        $this->assertStringContainsString(':root:not([data-theme])', $this->read('themes/paper.css'));
    }

    #[DataProvider('themes')]
    public function test_every_theme_is_reachable_by_name(string $theme): void
    {
        $this->assertStringContainsString(
            "[data-theme=\"{$theme}\"]",
            $this->read("themes/{$theme}.css"),
            "Theme \"{$theme}\" cannot be selected by name.",
        );
    }

    /**
     * Tokens a sheet asks for. Bootstrap's own are excluded: it defines them.
     *
     * @return list<string>
     */
    private function used(): array
    {
        $used = [];

        foreach (self::CONSUMERS as $sheet) {
            preg_match_all('~var\(\s*(--[a-z0-9-]+)~i', $this->read($sheet), $matches);
            $used = [...$used, ...$matches[1]];
        }

        return array_values(array_unique(array_filter(
            $used,
            static fn (string $token): bool => !str_starts_with($token, '--bs-'),
        )));
    }

    /**
     * The tokens one sheet asks for.
     *
     * @return list<string>
     */
    private function asked(string $css): array
    {
        preg_match_all('~var\(\s*(--[a-z0-9-]+)~i', $css, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * @return list<string>
     */
    private function defined(string $css): array
    {
        preg_match_all('~^\s*(--[a-z0-9-]+)\s*:~im', $css, $matches);

        return $matches[1];
    }

    private function read(string $path): string
    {
        $file = $path === 'admin.css'
            ? AdminServiceProvider::assets() . '/admin.css'
            : self::CSS . '/' . $path;

        return file_get_contents($file) ?: self::fail("Missing stylesheet: {$path}.");
    }
}
