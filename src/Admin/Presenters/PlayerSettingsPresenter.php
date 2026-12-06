<?php

declare(strict_types=1);

namespace App\Admin\Presenters;

use App\Player\PlayerSettings;
use Hydra\Admin\Contracts\PresenterInterface;
use Hydra\Auth\Contracts\GuardInterface;

final class PlayerSettingsPresenter implements PresenterInterface
{
    public function __construct(
        private readonly PlayerSettings $settings,
        private readonly GuardInterface $guard,
    ) {}

    public function present(): array
    {
        return ['settings' => $this->settings->of((int) $this->guard->id())];
    }
}
