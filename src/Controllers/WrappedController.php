<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Listening\Wrapped;
use Hydra\Admin\Contracts\TimezoneInterface;
use Hydra\Auth\AuthenticateMiddleware;
use Hydra\Auth\Contracts\GuardInterface;
use Hydra\Http\Attributes\Route;
use Hydra\Http\Exceptions\NotFoundException;
use Hydra\Http\Responder;
use Hydra\View\Contracts\ViewInterface;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface as Response;

/**
 * A year in review, readable all year round; home points at it in the
 * season (Wrapped::isSeason). Its foot has the listener's all-time numbers,
 * which Echo kept on /profile.
 */
final class WrappedController extends Controller
{
    public function __construct(
        Responder $respond,
        ViewInterface $view,
        private readonly Wrapped $wrapped,
        private readonly GuardInterface $guard,
        private readonly ClockInterface $clock,
        private readonly TimezoneInterface $timezone,
    ) {
        parent::__construct($respond, $view);
    }

    #[Route('/wrapped', middleware: [AuthenticateMiddleware::class])]
    public function index(): Response
    {
        return $this->year(Wrapped::seasonYear($this->now()));
    }

    #[Route('/wrapped/{year}', middleware: [AuthenticateMiddleware::class])]
    public function show(string $year): Response
    {
        $now = $this->now();

        if (preg_match('/^\d{4}$/', $year) !== 1 || (int) $year < Wrapped::FIRST_YEAR || (int) $year > (int) $now->format('Y')) {
            throw new NotFoundException('There is no review for that year.');
        }

        return $this->year((int) $year);
    }

    private function year(int $year): Response
    {
        $user = (int) $this->guard->id();
        $zone = $this->timezone->zone();
        $now = $this->now();

        return $this->render('listening/wrapped', [
            'review' => $this->wrapped->review($user, $year, $zone),
            'allTime' => $this->wrapped->allTime($user, $zone),
            'years' => $this->wrapped->years($user, $now),
            'inProgress' => $year === (int) $now->format('Y'),
        ]);
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone($this->timezone->zone());
    }
}
