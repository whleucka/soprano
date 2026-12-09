<?php /** @var \App\View\Template $this */ ?>
<?php /** @var string $slug one of HomeController::SECTIONS */ ?>
<?php /** @var array{heading: string, icon: string, live: ?string} $about its entry there */ ?>
<?php /** @var array<string, mixed> $section its rows, as HomeController::section() gives them */ ?>
<?php /* One of home's rows. Some keep themselves current while home is open
   (`live`): your likes and plays when the player announces one
   on the page, everyone else's every few minutes. Each asks for itself
   again (GET /home/{slug}/row) and takes its own place, and is drawn even when
   empty, hidden, so the first like or play has somewhere to land. */ ?>
<?php $live = $about['live'] ?>
<?php $empty = ($section['albums'] ?? $section['tracks'] ?? []) === [] ?>
<section class="lib-section" id="home-<?= $this->e($slug) ?>" aria-labelledby="<?= $this->e($slug) ?>"<?= $empty ? ' hidden' : '' ?><?php if ($live !== null): ?> hx-get="/home/<?= $this->e($slug) ?>/row" hx-trigger="<?= $this->e($live) ?>" hx-swap="outerHTML" hx-nonce="<?= $this->e($this->cspNonce()) ?>"<?php endif ?>>
    <?= $this->partial('partials/library/row-head', ['id' => $slug, 'title' => $about['heading'], 'icon' => $about['icon'], 'more' => "/home/{$slug}"]) ?>
    <?php if (!$empty): ?>
    <?= $this->partial('listening/section-body', ['section' => $section, 'back' => '/home', 'row' => true]) ?>
    <?php endif ?>
</section>
