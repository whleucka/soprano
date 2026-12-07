<?php /** @var \App\View\Template $this */ ?>
<?php /** @var array<string, mixed> $review from Listening\Wrapped::review() */ ?>
<?php /** @var array<string, mixed> $allTime from Listening\Wrapped::allTime() */ ?>
<?php /** @var list<int> $years */ ?>
<?php /** @var \App\Player\Listings $listings */ ?>
<?php /** @var bool $inProgress the year is not over */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?><?= $review['year'] ?> in review · Soprano<?php $this->stop() ?>
<?php $t = $review['totals'] ?>
<?php $n = static fn (int $v): string => number_format($v) ?>

<p class="lib-kind">Your year in review</p>
<h1 class="lib-title"><?= $review['year'] ?></h1>
<?php if (count($years) > 1): ?>
<nav class="wr-years" aria-label="Other years">
    <?php foreach ($years as $y): ?>
    <a class="btn btn-sm <?= $y === $review['year'] ? 'btn-primary' : 'btn-outline-secondary' ?>" href="/wrapped/<?= $y ?>"<?= $y === $review['year'] ? ' aria-current="page"' : '' ?>><?= $y ?></a>
    <?php endforeach ?>
</nav>
<?php endif ?>

<?php if ($t['plays'] === 0): ?>
<p class="lib-empty">Nothing played in <?= $review['year'] ?> yet: press play and check back.</p>
<?php else: ?>
<p class="lib-meta">
    <?= $n($t['plays']) ?> plays · <?= $t['hours'] >= 2 ? $n($t['hours']) . ' hours' : $n($t['minutes']) . ' minutes' ?> · <?= $t['days'] ?> <?= $t['days'] === 1 ? 'day' : 'days' ?>
    <?php if ($review['since'] !== null): ?><br>Counting from <?= $this->e($review['since']['date']) ?>, when Soprano started keeping score.<?php endif ?>
    <?php if ($inProgress): ?><br><?= $review['year'] ?> is not over yet: this grows as you listen.<?php endif ?>
</p>

<dl class="wr-stats">
    <div><dt>minutes listened</dt><dd><?= $n($t['minutes']) ?></dd></div>
    <div><dt>different tracks</dt><dd><?= $n($t['tracks']) ?></dd></div>
    <div><dt>artists</dt><dd><?= $n($t['artists']) ?></dd></div>
    <div><dt>albums</dt><dd><?= $n($t['albums']) ?></dd></div>
    <?php if ($review['liked'] > 0): ?><div><dt>tracks hearted</dt><dd><?= $n($review['liked']) ?></dd></div><?php endif ?>
</dl>

<ul class="wr-facts">
    <?php if ($review['top_tracks'] !== []): ?>
    <?php $song = $review['top_tracks'][0] ?>
    <li>Your song of the year: <a href="/track/<?= $this->e($song['hash']) ?>"><?= $this->e($song['title']) ?></a> by <?= $this->e($song['artist']) ?>, <?= $n($song['plays']) ?> plays.</li>
    <?php endif ?>
    <?php if ($review['obsession'] !== null): ?>
    <li>Your <?= $this->e($review['obsession']['month']) ?> obsession was <a href="/artist/<?= $this->e($review['obsession']['hash']) ?>"><?= $this->e($review['obsession']['artist']) ?></a>, <?= $n($review['obsession']['plays']) ?> plays.</li>
    <?php endif ?>
    <?php if ($review['listening_age'] !== null): ?>
    <?php $age = $review['listening_age'] ?>
    <li><i class="bi bi-hourglass-split" aria-hidden="true"></i> Your listening age is <strong><?= $age['age'] ?></strong>. <?= $age['from'] === $age['to'] ? 'Most of your plays came out in ' . $age['from'] : 'Half your plays came out between ' . $age['from'] . ' and ' . $age['to'] ?>, like someone who turned <?= \App\Listening\Wrapped::COMING_OF_AGE ?> around <?= $age['middle'] ?>.</li>
    <?php endif ?>
    <?php if ($review['daypart'] !== null): ?>
    <li><i class="bi <?= $this->e($review['daypart']['icon']) ?>" aria-hidden="true"></i> You're a <strong><?= $this->e($review['daypart']['label']) ?></strong>. <?= $this->e($review['daypart']['blurb']) ?>: <?= $review['daypart']['share'] ?>% of your plays, busiest at <?= $this->e($review['daypart']['peak_hour']) ?>.</li>
    <?php endif ?>
    <?php if ($review['streak'] !== null): ?>
    <li>Longest streak: <?= $review['streak']['days'] ?> days in a row with music, <?= $this->e($review['streak']['from']) ?> to <?= $this->e($review['streak']['to']) ?>.</li>
    <?php endif ?>
    <?php if ($review['peak_day'] !== null): ?>
    <li>Biggest day: <?= $this->e($review['peak_day']['date']) ?>, with <?= $n($review['peak_day']['plays']) ?> plays.</li>
    <?php endif ?>
</ul>

<?php if ($review['top_artists'] !== []): ?>
<section class="lib-section" aria-labelledby="top-artists">
    <h2 class="lib-h2" id="top-artists">Top artists</h2>
    <ol class="lib-grid">
        <?php foreach ($review['top_artists'] as $a): ?>
        <li>
            <a class="lib-card" href="/artist/<?= $this->e($a['hash']) ?>">
                <?= $this->partial('partials/library/cover', ['key' => $a['image'], 'alt' => '', 'size' => 'sm', 'icon' => 'bi-person']) ?>
                <span class="lib-card-title"><?= $this->e($a['name']) ?></span>
                <span class="lib-card-meta"><?= $n($a['plays']) ?> plays</span>
            </a>
        </li>
        <?php endforeach ?>
    </ol>
</section>
<?php endif ?>

<?php if ($review['top_tracks'] !== []): ?>
<section class="lib-section" aria-labelledby="top-tracks">
    <h2 class="lib-h2" id="top-tracks">Top tracks</h2>
    <?php $playUrl = '/player/play/list/' . $listings->remember('wrapped', array_column($review['top_tracks'], 'id')) ?>
    <p class="lib-play-all"><button class="btn btn-primary btn-sm" type="button" data-play="<?= $this->e($playUrl) ?>" data-index="0"><i class="bi bi-play-fill" aria-hidden="true"></i> Play</button></p>
    <ol class="wr-bars wr-tracks">
        <?php foreach ($review['top_tracks'] as $i => $tr): ?>
        <li>
            <span class="wr-bar-label"><button class="btn btn-link btn-sm wr-play" type="button" data-play="<?= $this->e($playUrl) ?>" data-index="<?= $i ?>" data-track="<?= $this->e($tr['hash']) ?>" title="Play from here"><i class="bi bi-play-fill" aria-hidden="true"></i><span class="visually-hidden">Play <?= $this->e($tr['title']) ?></span></button> <a href="/track/<?= $this->e($tr['hash']) ?>"><?= $this->e($tr['title']) ?></a> <span class="lib-card-meta"><?= $this->e($tr['artist']) ?></span></span>
            <meter min="0" max="<?= $review['top_tracks'][0]['plays'] ?>" value="<?= $tr['plays'] ?>"></meter>
            <span class="wr-bar-count"><?= $n($tr['plays']) ?></span>
        </li>
        <?php endforeach ?>
    </ol>
</section>
<?php endif ?>

<?php if ($review['top_albums'] !== []): ?>
<section class="lib-section" aria-labelledby="top-albums">
    <h2 class="lib-h2" id="top-albums">Top albums</h2>
    <ol class="lib-grid">
        <?php foreach ($review['top_albums'] as $al): ?>
        <li>
            <a class="lib-card" href="/album/<?= $this->e($al['hash']) ?>">
                <?= $this->partial('partials/library/cover', ['key' => $al['cover'], 'alt' => '', 'size' => 'sm', 'icon' => 'bi-disc']) ?>
                <span class="lib-card-title"><?= $this->e($al['title']) ?></span>
                <span class="lib-card-meta"><?= $this->e($al['artist']) ?> · <?= $n($al['plays']) ?> plays</span>
            </a>
        </li>
        <?php endforeach ?>
    </ol>
</section>
<?php endif ?>

<?php if ($review['top_genres'] !== []): ?>
<section class="lib-section" aria-labelledby="top-genres">
    <h2 class="lib-h2" id="top-genres">Top genres</h2>
    <ol class="wr-bars">
        <?php foreach ($review['top_genres'] as $g): ?>
        <li>
            <span class="wr-bar-label"><?= $this->e($g['genre']) ?></span>
            <meter min="0" max="<?= $review['top_genres'][0]['plays'] ?>" value="<?= $g['plays'] ?>"></meter>
            <span class="wr-bar-count"><?= $n($g['plays']) ?></span>
        </li>
        <?php endforeach ?>
    </ol>
</section>
<?php endif ?>

<section class="lib-section" aria-labelledby="by-month">
    <h2 class="lib-h2" id="by-month">Month by month</h2>
    <ol class="wr-bars">
        <?php foreach ($review['by_month'] as $m): ?>
        <li>
            <span class="wr-bar-label"><?= $this->e($m['month']) ?></span>
            <meter min="0" max="<?= $review['by_month_max'] ?>" value="<?= $m['plays'] ?>"></meter>
            <span class="wr-bar-count"><?= $n($m['plays']) ?></span>
        </li>
        <?php endforeach ?>
    </ol>
</section>

<section class="lib-section" aria-labelledby="by-hour">
    <h2 class="lib-h2" id="by-hour">Listening clock</h2>
    <ol class="wr-bars wr-clock">
        <?php foreach ($review['by_hour'] as $h => $plays): ?>
        <li>
            <span class="wr-bar-label"><?= $this->e(\App\Listening\Wrapped::hourLabel($h)) ?></span>
            <meter min="0" max="<?= $review['by_hour_max'] ?>" value="<?= $plays ?>"></meter>
            <span class="wr-bar-count"><?= $n($plays) ?></span>
        </li>
        <?php endforeach ?>
    </ol>
</section>
<?php endif ?>

<section class="lib-section" aria-labelledby="all-time">
    <h2 class="lib-h2" id="all-time">All time</h2>
    <?php if ($allTime['plays'] === 0): ?>
    <p class="lib-empty">No plays yet.</p>
    <?php else: ?>
    <dl class="wr-stats">
        <div><dt>plays</dt><dd><?= $n($allTime['plays']) ?></dd></div>
        <div><dt>hours listened</dt><dd><?= $n($allTime['hours']) ?></dd></div>
        <div><dt>different tracks</dt><dd><?= $n($allTime['tracks']) ?></dd></div>
        <div><dt>artists</dt><dd><?= $n($allTime['artists']) ?></dd></div>
        <div><dt>albums</dt><dd><?= $n($allTime['albums']) ?></dd></div>
        <div><dt>liked tracks</dt><dd><?= $n($allTime['likes']) ?></dd></div>
        <div><dt>playlists</dt><dd><?= $n($allTime['playlists']) ?></dd></div>
    </dl>
    <p class="lib-meta">
        <?php if ($allTime['top_artist'] !== null): ?>Most played: <a href="/artist/<?= $this->e($allTime['top_artist']['hash']) ?>"><?= $this->e($allTime['top_artist']['name']) ?></a>.<?php endif ?>
        <?php if ($allTime['top_genre'] !== null): ?> Top genre: <?= $this->e($allTime['top_genre']['genre']) ?>.<?php endif ?>
        <?php if ($allTime['first_play'] !== null): ?> Listening since <?= $this->e($allTime['first_play']) ?>.<?php endif ?>
    </p>
    <?php endif ?>
</section>
