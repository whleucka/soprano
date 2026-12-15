<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Admin\Presenters\PlayerSettingsPresenter;
use App\Auth\CurrentUser;
use App\Player\PlayerSession;
use App\Player\PlayerSettings;
use Hydra\Admin\Chrome;
use Hydra\Admin\ModuleRegistry;
use Hydra\Admin\Notice;
use Hydra\Admin\Renderer;
use Hydra\Auth\AuthenticateMiddleware;
use Hydra\Http\Attributes\Route;
use Hydra\Http\Attributes\RouteGroup;
use Hydra\Http\Exceptions\NotFoundException;
use Hydra\Http\ParsedBody;
use Hydra\Http\Responder;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The settings module's Player screen. /profile, Echo's address for it,
 * still leads here; the stats that were there are on Wrapped.
 */
#[RouteGroup(middleware: [AuthenticateMiddleware::class])]
final class PlayerSettingsController
{
    public function __construct(
        private readonly ModuleRegistry $registry,
        private readonly Chrome $chrome,
        private readonly Renderer $renderer,
        private readonly CurrentUser $currentUser,
        private readonly PlayerSettings $settings,
        private readonly PlayerSession $session,
        private readonly PlayerSettingsPresenter $presenter,
        private readonly Responder $respond,
    ) {}

    /** Echo's address, kept for the links to it. */
    #[Route('/profile')]
    public function profile(): Response
    {
        return $this->respond->redirect('/admin/settings/player', 301);
    }

    public function save(Request $request): Response
    {
        $id = $this->currentUser->id();
        $input = ParsedBody::fromRequest($request);
        $shuffle = $input->string('shuffle') === '1';
        $repeat = $input->string('repeat');

        // Not audited, like the theme: nobody needs to ask who chose their own shuffle.
        $this->settings->save($id, $shuffle, $repeat, $input->string('crossfade') === '1', $input->string('data_saver') === '1', $input->string('transcode') === '1');
        $this->settings->shareListening($id, $input->string('share_listening') !== '0');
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
