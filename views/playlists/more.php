<?php /** @var \App\View\Template $this */ ?>
<?php /** @var string $hash the playlist's hash, or "liked" */ ?>
<?php /** @var string $source */ ?>
<?php /** @var string|null $removeFrom a real playlist's hash: its rows can be taken off it */ ?>
<?php /** @var list<array<string, mixed>> $tracks */ ?>
<?php /** @var string $playUrl */ ?>
<?php /** @var int $offset */ ?>
<?php /** @var string|null $more */ ?>
<?php /* A playlist's next batch, swapped in for the list's tail. */ ?>
<?= $this->partial('partials/library/tracks', ['tracks' => $tracks, 'back' => "/playlists/{$hash}", 'showAlbum' => true, 'removeFrom' => $removeFrom, 'source' => $source, 'playUrl' => $playUrl, 'offset' => $offset, 'more' => $more, 'rowsOnly' => true]) ?>
