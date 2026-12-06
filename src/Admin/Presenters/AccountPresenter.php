<?php

declare(strict_types=1);

namespace App\Admin\Presenters;

use App\Entities\User;
use App\View\Avatars;
use App\ViewModels\AvatarViewModel;
use App\ViewModels\ChangeEmailViewModel;
use App\ViewModels\DeleteAccountViewModel;
use App\ViewModels\ChangePasswordViewModel;
use Hydra\Admin\Contracts\PresenterInterface;
use Hydra\Auth\Contracts\GuardInterface;
use Hydra\Http\Exceptions\NotFoundException;

final class AccountPresenter implements PresenterInterface
{
    public function __construct(
        private readonly GuardInterface $guard,
        private readonly Avatars $avatars,
    ) {}

    /**
     * @param array<string, string> $errors
     * @param string $form which of the forms the errors belong to
     */
    public function present(array $errors = [], string $form = 'password'): array
    {
        $user = $this->guard->user();

        if (!$user instanceof User) {
            throw new NotFoundException;
        }

        return [
            'user' => $user,
            'vm' => new ChangePasswordViewModel($form === 'password' ? $errors : []),
            'emailVm' => new ChangeEmailViewModel($form === 'email' ? $errors : []),
            'deleteVm' => new DeleteAccountViewModel($form === 'delete' ? $errors : []),
            'avatarVm' => new AvatarViewModel($this->avatars->of($user), $form === 'avatar' ? $errors : []),
        ];
    }
}
