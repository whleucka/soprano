<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Admin\Presenters\PlayerSettingsPresenter;
use App\Player\PlayerSession;
use App\Player\PlayerSettings;
use Hydra\Admin\Chrome;
use Hydra\Admin\ModuleRegistry;
use Hydra\Admin\Notice;
use Hydra\Admin\Renderer;
use Hydra\Auth\AuthenticateMiddleware;
use Hydra\Auth\Contracts\GuardInterface;
use Hydra\Http\Attributes\Route;
use Hydra\Http\Exceptions\NotFoundException;
use Hydra\Http\ParsedBody;
use Hydra\Http\Responder;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The settings module's Player screen: Echo's profile switches. Echo's
 * /profile is now this screen, and its stats moved to Wrapped.
 */
final class PlayerSettingsController
{
    public function __construct(
        private readonly ModuleRegistry $registry,
        private readonly Chrome $chrome,
        private readonly Renderer $renderer,
        private readonly GuardInterface $guard,
        private readonly PlayerSettings $settings,
        private readonly PlayerSession $session,
        private readonly PlayerSettingsPresenter $presenter,
        private readonly Responder $respond,
    ) {}

    /** Echo's profile page: the player switches live in settings now. */
    #[Route('/profile', middleware: [AuthenticateMiddleware::class])]
    public function profile(): Response
    {
        return $this->respond->redirect('/admin/settings/player', 301);
    }

    public function save(Request $request): Response
    {
        $id = (int) ($this->guard->id() ?? throw new NotFoundException);
        $input = ParsedBody::fromRequest($request);
        $shuffle = $input->string('shuffle') === '1';
        $repeat = $input->string('repeat');

        // Not audited, like the theme: nobody needs to ask who chose their own shuffle.
        $this->settings->save($id, $shuffle, $repeat, $input->string('crossfade') === '1', $input->string('data_saver') === '1', $input->string('transcode') === '1');
        $this->session->applyDefaults($shuffle, $this->settings->of($id)['repeat']);

        $blueprint = $this->registry->find('settings') ?? throw new NotFoundException;

        return $this->renderer->screen(
            $request,
            $this->chrome->screen($blueprint, 'Player', notice: Notice::saved()),
            'admin/settings/player',
            $this->presenter->present(),
        );
    }
}
