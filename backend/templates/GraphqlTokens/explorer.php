<?php
/** @var \App\View\AppView $this */
$endpoint = $this->Url->build(['controller' => 'Graphql', 'action' => 'index']);
$this->start('graphqlExplorerCss');
?>
<link rel="stylesheet" href="<?= h($this->Url->assetUrl('js/' . $this->Caps->graphqlExplorerCssName())) ?>">
<?php
$this->end();
$this->start('graphqlExplorerScript');
?>
<script type="module" src="<?= h($this->Url->assetUrl('js/' . $this->Caps->graphqlExplorerJsName())) ?>"></script>
<?php $this->end(); ?>
<div class="d-flex flex-wrap align-items-center justify-content-between mb-3">
    <h1 class="h3 mb-2">GraphQL Explorer</h1>
    <?= $this->Html->link('Gestisci token API', ['action' => 'index'], ['class' => 'btn btn-outline-primary mb-2']) ?>
</div>
<p class="text-muted mb-3">Interroga <code><?= h($endpoint) ?></code> in sola lettura
    con la tua sessione CAPS. Non serve un token. Apri Docs per esplorare lo schema.</p>
<div id="caps-graphql-explorer" data-endpoint="<?= h($endpoint) ?>"
    style="height: 72vh; min-height: 480px; width: 100%; min-width: 0;">
    <p role="status">Caricamento di GraphQL Explorer...</p>
    <noscript>Abilita JavaScript per utilizzare l'editor.</noscript>
</div>
