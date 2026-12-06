<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Player\PlayerSettings;
use App\Repositories\PreferenceRepository;
use App\Tests\Support\TestApp;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class PlayerSettingsFlowTest extends TestCase
{
    private TestApp $app;

    private int $listener;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->listener = $this->app->seed('listener');
        $this->app->login('listener');
    }

    public function test_the_defaults_until_something_is_saved(): void
    {
        $this->app->http()->get('/admin/settings/player')->assertOk()
            ->assertSee('Player')
            ->assertSee('id="player-transcode" name="transcode" value="1" checked')
            ->assertDontSee('id="player-shuffle" name="shuffle" value="1" checked');
    }

    public function test_saving_keeps_the_five_preferences(): void
    {
        $this->app->http()->post('/admin/settings/player', ['shuffle' => '1', 'repeat' => 'all', 'crossfade' => '1', 'data_saver' => '1', 'transcode' => '0'])
            ->assertOk()
            ->assertSee('id="player-shuffle" name="shuffle" value="1" checked');

        $prefs = $this->app->get(PreferenceRepository::class)->all($this->listener);
        $this->assertSame(
            ['1', 'all', '1', '1', '0'],
            [$prefs[PlayerSettings::SHUFFLE], $prefs[PlayerSettings::REPEAT], $prefs[PlayerSettings::CROSSFADE], $prefs[PlayerSettings::DATA_SAVER], $prefs[PlayerSettings::TRANSCODE]],
        );
    }

    public function test_an_unknown_repeat_mode_is_saved_as_off(): void
    {
        $this->app->http()->post('/admin/settings/player', ['repeat' => 'forever'])->assertOk();

        $this->assertSame('off', $this->app->get(PlayerSettings::class)->of($this->listener)['repeat']);
    }

    public function test_the_old_profile_page_leads_here(): void
    {
        $this->app->http()->get('/profile')->assertRedirect('/admin/settings/player');
        $this->app->http()->get('/admin/settings')->assertSee('/admin/settings/player');
    }
}
