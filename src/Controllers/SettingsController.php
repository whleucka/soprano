<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Admin\Avatar;
use App\Auth\AccountDeletion;
use App\Admin\Presenters\AccountPresenter;
use App\Admin\Presenters\AppearancePresenter;
use App\Admin\Presenters\RegionalPresenter;
use App\Entities\Audit;
use App\Entities\User;
use App\Jobs\SendEmailChangeLink;
use App\Repositories\AuditRepository;
use App\Repositories\PreferenceRepository;
use App\Repositories\UserRepository;
use App\Security\CurrentPassword;
use App\View\Themes;
use App\View\Timezones;
use Hydra\Admin\Chrome;
use Hydra\Admin\Flag;
use Hydra\Admin\ModuleRegistry;
use Hydra\Admin\Notice;
use Hydra\Admin\Renderer;
use Hydra\Admin\Uploads;
use Hydra\Auth\Contracts\ApiTokenStoreInterface;
use Hydra\Auth\Contracts\AuthenticatableInterface;
use Hydra\Auth\Contracts\GuardInterface;
use Hydra\Auth\Contracts\HasherInterface;
use Hydra\Http\Exceptions\NotFoundException;
use Hydra\Http\ParsedBody;
use Hydra\Http\Responder;
use Hydra\Session\Contracts\SessionInterface;
use Hydra\Http\Status;
use Hydra\Queue\Contracts\QueueInterface;
use Hydra\Validation\Rules\Confirmed;
use Hydra\Validation\Rules\Email;
use Hydra\Validation\Rules\MaxLength;
use Hydra\Validation\Rules\MinLength;
use Hydra\Validation\Rules\Required;
use Hydra\Validation\Validator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The write half of the settings module. Its screens are declared there and
 * routed by the scanner like any other, so this is an ordinary action that
 * happens to render back into the admin's own chrome.
 */
final class SettingsController
{
    /** The same ceiling the login form holds a password to. */
    private const MAX_PASSWORD = 4096;

    /** The column's width. */
    private const MAX_EMAIL = 255;

    private const EMAIL_FORM = 'email';

    private const AVATAR_FORM = 'avatar';

    private const DELETE_FORM = 'delete';

    public function __construct(
        private readonly ModuleRegistry $registry,
        private readonly Chrome $chrome,
        private readonly Renderer $renderer,
        private readonly GuardInterface $guard,
        private readonly PreferenceRepository $preferences,
        private readonly Themes $themes,
        private readonly Timezones $timezones,
        private readonly AppearancePresenter $presenter,
        private readonly RegionalPresenter $regionalPresenter,
        private readonly AccountPresenter $accountPresenter,
        private readonly UserRepository $users,
        private readonly HasherInterface $hasher,
        private readonly CurrentPassword $currentPassword,
        private readonly Validator $validator,
        private readonly AuditRepository $audit,
        private readonly QueueInterface $queue,
        private readonly LoggerInterface $logger,
        private readonly ApiTokenStoreInterface $apiTokens,
        private readonly Uploads $uploads,
        private readonly AccountDeletion $deletion,
        private readonly SessionInterface $session,
        private readonly Responder $respond,
    ) {}

    public function saveAccount(Request $request): Response
    {
        $user = $this->guard->user();

        if (!$user instanceof User) {
            throw new NotFoundException;
        }

        // Three forms on one screen, and a screen submits to one handler.
        $input = ParsedBody::fromRequest($request);

        return match ($input->string('intent')) {
            self::EMAIL_FORM => $this->changeEmail($request, $user, $input),
            self::AVATAR_FORM => $this->changeAvatar($request, $user, $input),
            self::DELETE_FORM => $this->deleteAccount($request, $user, $input),
            default => $this->changePassword($request, $user, $input),
        };
    }

    /**
     * The account's own picture, held to the rules the Users module holds an
     * admin's upload to. The new file is stored before the row points at it
     * and the old one deleted only after, so a failure partway leaves the
     * account showing a picture rather than a hole.
     */
    private function changeAvatar(Request $request, User $user, ParsedBody $input): Response
    {
        if (Flag::of($input->string('avatar_remove'))) {
            $this->users->updateAvatar($user->id, null);
            $this->uploads->delete($user->avatar);

            // Removing a picture that was never there changes nothing to record.
            if ($user->avatar !== null) {
                $this->record($user, 'account.avatar_removed');
            }

            return $this->avatarChanged($request, $user);
        }

        $upload = $request->getUploadedFiles()['avatar'] ?? null;
        $result = $this->validator->validate(['avatar' => $upload], [
            'avatar' => [new Required('Choose a picture to upload.'), ...Avatar::rules()],
        ]);

        if (!$result->passes() || !$upload instanceof UploadedFileInterface) {
            return $this->account($request, $result->errors(), self::AVATAR_FORM, status: Status::UnprocessableEntity);
        }

        $key = $this->uploads->store($upload, Avatar::DIRECTORY);

        try {
            $this->users->updateAvatar($user->id, $key, $this->uploads->nameFor($upload, $key));
        } catch (Throwable $failure) {
            $this->uploads->delete($key);

            throw $failure;
        }

        $this->uploads->delete($user->avatar);
        $this->record($user, 'account.avatar_changed');

        return $this->avatarChanged($request, $user);
    }

    /** The guard holds the user it signed in, so it is handed the new picture too. */
    private function avatarChanged(Request $request, User $user): Response
    {
        $this->guard->refresh($this->users->byIdentifier($user->id) ?? throw new NotFoundException);

        return $this->account($request, notice: Notice::saved());
    }

    private function changePassword(Request $request, User $user, ParsedBody $input): Response
    {
        $data = [
            'current_password' => $input->string('current_password'),
            'password' => $input->string('password'),
            'password_confirmation' => $input->string('password_confirmation'),
        ];

        $result = $this->validator->validate($data, [
            'current_password' => [
                new Required('Enter your current password.'),
                new MaxLength(self::MAX_PASSWORD),
            ],
            'password' => [
                new Required('Choose a new password.'),
                new MinLength(8),
                new MaxLength(self::MAX_PASSWORD),
                new Confirmed(message: 'The passwords do not match.'),
            ],
        ]);

        if (!$result->passes()) {
            return $this->account($request, $result->errors(), status: Status::UnprocessableEntity);
        }

        if (!$this->currentPassword->matches($user, $data['current_password'])) {
            return $this->account(
                $request,
                ['current_password' => 'That is not your current password.'],
                status: Status::UnprocessableEntity,
            );
        }

        $this->users->updatePassword($user->id, $this->hasher->hash($data['password']));
        // The same as a reset: a password changed because someone else had it
        // must not leave them a bearer token that outlives it.
        $this->apiTokens->revokeAll($user);
        $this->guard->refresh($this->users->byIdentifier($user->id) ?? throw new NotFoundException);
        $this->record($user, 'account.password_changed');

        return $this->account($request, notice: Notice::saved());
    }

    /**
     * Asks, and does not apply: the address moves only when the link sent to
     * it is opened, so a typo or an address that is not theirs changes nothing.
     */
    private function changeEmail(Request $request, User $user, ParsedBody $input): Response
    {
        $data = [
            'email' => trim($input->string('email')),
            'current_password' => $input->string('current_password'),
        ];

        $result = $this->validator->validate($data, [
            'email' => [
                new Required('Enter the new address.'),
                new Email,
                new MaxLength(self::MAX_EMAIL),
            ],
            'current_password' => [
                new Required('Enter your current password.'),
                new MaxLength(self::MAX_PASSWORD),
            ],
        ]);

        if (!$result->passes()) {
            return $this->account($request, $result->errors(), self::EMAIL_FORM, status: Status::UnprocessableEntity);
        }

        // The password first: whether an address is taken is somebody else's
        // account, and only the password's budget keeps it from being asked
        // one address after another.
        $errors = match (true) {
            strcasecmp($data['email'], $user->email) === 0 => ['email' => 'That is already your address.'],
            !$this->currentPassword->matches($user, $data['current_password']) => ['current_password' => 'That is not your current password.'],
            $this->users->byEmail($data['email']) !== null => ['email' => 'That email address is already in use.'],
            default => [],
        };

        if ($errors !== []) {
            return $this->account($request, $errors, self::EMAIL_FORM, status: Status::UnprocessableEntity);
        }

        $this->queue->push(SendEmailChangeLink::class, ['user' => $user->id, 'email' => $data['email']]);

        return $this->account($request, notice: Notice::success(
            "A link is on its way to {$data['email']}. Your address changes when you open it.",
        ));
    }

    /**
     * The account's owner deleting it, as Echo's profile let them: the
     * password again, and never the last admin, who would leave nobody to
     * run the admin. The audit keeps that it happened; AccountDeletion says
     * what goes and what stays.
     */
    private function deleteAccount(Request $request, User $user, ParsedBody $input): Response
    {
        $password = $input->string('current_password');

        $errors = match (true) {
            $password === '' || strlen($password) > self::MAX_PASSWORD => ['current_password' => 'Enter your password to delete your account.'],
            $this->deletion->isLastAdmin($user->id) => ['current_password' => 'You are the only admin: make someone else an admin before deleting your account.'],
            !$this->currentPassword->matches($user, $password) => ['current_password' => 'That is not your password: your account was not deleted.'],
            default => [],
        };

        if ($errors !== []) {
            return $this->account($request, $errors, self::DELETE_FORM, status: Status::UnprocessableEntity);
        }

        $this->record($user, 'account.deleted');
        $this->deletion->delete($user->id);
        $this->uploads->delete($user->avatar);
        $this->guard->logout();
        $this->session->flash('status', 'Your account has been deleted.');

        return $this->respond->redirect('/login');
    }

    /**
     * Filed under the users module and the row's id, beside the rows an admin's
     * edits leave, so one account's history reads the same whoever changed it.
     * Swallowed like the listener's write: the change has already happened.
     */
    private function record(User $user, string $message, ?string $old = null, ?string $new = null): void
    {
        try {
            $this->audit->record(new Audit('users', (string) $user->id, $old, $new, $user->id, $user->username, $message));
        } catch (Throwable $e) {
            $this->logger->warning('Could not record audit: ' . $e->getMessage(), ['exception' => $e]);
        }
    }

    public function saveAppearance(Request $request): Response
    {
        $user = $this->guard->user() ?? throw new NotFoundException;
        $chosen = ParsedBody::fromRequest($request)->string(Themes::PREFERENCE);

        // Validated against the directory rather than a list: a theme that is
        // not on disk cannot be applied, so accepting its name would leave the
        // page unstyled and the setting stuck.
        if (!$this->themes->has($chosen)) {
            return $this->screen(
                $request,
                Notice::failure('That theme is not available.'),
                Status::UnprocessableEntity,
            );
        }

        // Not audited: nobody will ever need to ask who chose their own palette.
        $this->preferences->set($user->getAuthIdentifier(), Themes::PREFERENCE, $chosen);

        return $this->screen($request, Notice::saved());
    }

    public function saveRegional(Request $request): Response
    {
        $user = $this->guard->user() ?? throw new NotFoundException;
        $chosen = ParsedBody::fromRequest($request)->string(Timezones::PREFERENCE);

        // Validated against PHP's own list for the same reason the theme is
        // validated against the directory: an identifier nothing recognises
        // throws where it is used, which is halfway down every screen that
        // renders a date.
        if (!$this->timezones->has($chosen)) {
            return $this->regional(
                $request,
                Notice::failure('That is not a timezone this installation knows.'),
                Status::UnprocessableEntity,
            );
        }

        $this->setTimezone($user, $chosen);

        return $this->regional($request, Notice::saved());
    }

    /**
     * Saved, and audited with the zone it replaced, the way the listener
     * records a field that moved: it decides every date the account reads, so
     * "why are my times off?" has an answer here. A save that left it where it
     * was is not recorded at all.
     */
    private function setTimezone(AuthenticatableInterface $user, string $chosen): void
    {
        $id = $user->getAuthIdentifier();
        $previous = $this->preferences->get($id, Timezones::PREFERENCE);

        $this->preferences->set($id, Timezones::PREFERENCE, $chosen);

        if ($previous !== $chosen && $user instanceof User) {
            $this->record($user, 'account.timezone_changed', $this->timezone($previous), $this->timezone($chosen));
        }
    }

    /** As JSON, like the listener's before and after; null when it was never set. */
    private function timezone(?string $value): ?string
    {
        return $value === null ? null : json_encode([Timezones::PREFERENCE => $value], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function screen(Request $request, Notice $notice, int|Status $status = Status::Ok): Response
    {
        $blueprint = $this->registry->find('settings') ?? throw new NotFoundException;

        return $this->renderer->screen(
            $request,
            $this->chrome->screen($blueprint, 'Appearance', notice: $notice),
            'admin/settings/appearance',
            $this->presenter->present(),
            status: $status,
        );
    }

    /** @param array<string, string> $errors */
    private function account(
        Request $request,
        array $errors = [],
        string $form = 'password',
        ?Notice $notice = null,
        int|Status $status = Status::Ok,
    ): Response {
        $blueprint = $this->registry->find('settings') ?? throw new NotFoundException;

        return $this->renderer->screen(
            $request,
            $this->chrome->screen($blueprint, 'Account', notice: $notice),
            'admin/settings/account',
            $this->accountPresenter->present($errors, $form),
            status: $status,
        );
    }

    private function regional(Request $request, Notice $notice, int|Status $status = Status::Ok): Response
    {
        $blueprint = $this->registry->find('settings') ?? throw new NotFoundException;

        return $this->renderer->screen(
            $request,
            $this->chrome->screen($blueprint, 'Regional', notice: $notice),
            'admin/settings/regional',
            $this->regionalPresenter->present(),
            status: $status,
        );
    }
}
