<?php /** @var \App\View\Template $this */ ?>
<?php /** @var array{albums?: list<array<string, mixed>>, tracks?: list<array<string, mixed>>, plays?: array<int, int>, who?: array<int, ?string>} $section */ ?>
<?php /** @var string $back */ ?>
<?php /** @var bool $row one row that scrolls sideways: home's view of the section */ ?>
<?php $row ??= false ?>
<?php if (isset($section['albums'])): ?>
<?= $this->partial('partials/library/albums', ['albums' => $section['albums'], 'row' => $row]) ?>
<?php elseif ($row): ?>
<?= $this->partial('partials/library/track-cards', ['tracks' => $section['tracks'] ?? [], 'who' => $section['who'] ?? [], 'plays' => $section['plays'] ?? [], 'source' => 'home']) ?>
<?php else: ?>
<?= $this->partial('partials/library/tracks', ['tracks' => $section['tracks'] ?? [], 'back' => $back, 'showAlbum' => true, 'plays' => $section['plays'] ?? [], 'who' => $section['who'] ?? [], 'source' => 'home']) ?>
<?php endif ?>
