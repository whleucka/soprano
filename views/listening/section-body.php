<?php /** @var \App\View\Template $this */ ?>
<?php /** @var array{albums?: list<array<string, mixed>>, tracks?: list<array<string, mixed>>, plays?: array<int, int>, who?: array<int, ?string>} $section */ ?>
<?php /** @var string $back */ ?>
<?php if (isset($section['albums'])): ?>
<?= $this->partial('partials/library/albums', ['albums' => $section['albums']]) ?>
<?php else: ?>
<?= $this->partial('partials/library/tracks', ['tracks' => $section['tracks'] ?? [], 'back' => $back, 'showAlbum' => true, 'plays' => $section['plays'] ?? [], 'who' => $section['who'] ?? [], 'source' => 'home']) ?>
<?php endif ?>
