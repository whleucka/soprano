<?php /** @var \App\View\Template $this */ ?>
<?php /** @var array<string, mixed>|null $remote a station or an episode playing in place of the queue */ ?>
<?php /** @var array<string, mixed>|null $now the track playing, with its list index */ ?>
<?php /** @var list<array<string, mixed>> $upcoming in the order they will play */ ?>
<?php /** @var int $more upcoming tracks past those listed */ ?>
<?php /** @var list<array<string, mixed>> $earlier played before the current one, nearest first */ ?>
<?php /** @var bool $shuffle */ ?>
<?php /** @var string $repeat */ ?>
<?php /** @var int $count */ ?>
<?php /** @var \App\View\Media $media */ ?>
<?php $this->extends('layouts/app') ?>
<?php $this->start('title') ?>Queue · Soprano<?php $this->stop() ?>
<?= $this->partial('player/queue-body', compact('remote', 'now', 'upcoming', 'more', 'earlier', 'shuffle', 'repeat', 'count')) ?>
