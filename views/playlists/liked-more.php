<?php /** @var \App\View\Template $this */ ?>
<?php /** @var list<array<string, mixed>> $tracks */ ?>
<?php /** @var string $playUrl */ ?>
<?php /** @var int $offset */ ?>
<?php /** @var string|null $more */ ?>
<?php /* The next batch of "Liked", swapped in for the list's tail. */ ?>
<?= $this->partial('partials/library/tracks', ['tracks' => $tracks, 'back' => '/playlists/liked', 'showAlbum' => true, 'source' => 'liked', 'playUrl' => $playUrl, 'offset' => $offset, 'more' => $more, 'rowsOnly' => true]) ?>
