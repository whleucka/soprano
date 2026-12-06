<?php /** @var \App\View\Template $this */ ?>
<?php /** @var \Hydra\Seo\Meta $meta */ ?>
<?php $this->extends('layouts/base') ?>
<?php /* The front door, for a guest only: a listener is sent to /home. */ ?>

<div class="page">
    <h1 class="page-title">Soprano</h1>
    <p class="page-lead">Your music library, streamed to your browser.</p>
    <p class="page-actions"><a href="/login">Sign in</a></p>
</div>
