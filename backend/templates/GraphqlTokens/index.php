<?php
/** @var \App\View\AppView $this */
$endpoint = $this->Url->build(['controller' => 'Graphql', 'action' => 'index'], ['fullBase' => true]);
?>
<div class="d-flex flex-wrap justify-content-between align-items-center mb-4">
    <h1 class="h3 mb-2">Analisi / Accesso API</h1>
    <?= $this->Html->link('Apri GraphQL Explorer', ['action' => 'explorer'], ['class' => 'btn btn-primary mb-2']) ?>
</div>
<p>Genera token personali per le API di CAPS in sola lettura.
    I token sono riservati agli amministratori e non permettono di accedere alle altre API di CAPS.</p>

<?php if ($newToken): ?>
<div class="alert alert-success">
    <h2 class="h5">Token generato</h2>
    <p>Copialo e conservalo in un luogo sicuro. Il token completo viene mostrato solo adesso:
        non sarà possibile recuperarlo in seguito.</p>
    <div class="input-group">
        <input id="new-graphql-token" type="text" class="form-control text-monospace"
            readonly autocomplete="off" spellcheck="false" aria-label="Nuovo token GraphQL"
            value="__CAPS_NEW_GRAPHQL_TOKEN__">
        <div class="input-group-append">
            <button type="button" class="btn btn-outline-success" id="copy-graphql-token">Copia</button>
        </div>
    </div>
    <span id="copy-graphql-status" class="small" role="status"></span>
</div>
<script>
document.getElementById('copy-graphql-token').addEventListener('click', async function () {
    const field = document.getElementById('new-graphql-token');
    const status = document.getElementById('copy-graphql-status');
    field.select();
    try {
        await navigator.clipboard.writeText(field.value);
        status.textContent = 'Token copiato.';
    } catch (error) {
        status.textContent = 'Copia manualmente il testo selezionato.';
    }
});
</script>
<?php endif; ?>

<?= $this->element('card-start', ['header' => 'Genera un token']) ?>
<?php if (!$Caps['readonly']): ?>
    <?= $this->Form->create(null, ['url' => ['action' => 'index'], 'type' => 'post']) ?>
    <input type="hidden" name="operation" value="create">
    <div class="form-group">
        <label for="token-label">Nome</label>
        <input id="token-label" name="label" class="form-control" maxlength="100" required
            placeholder="Es. Analisi piani di studio">
    </div>
    <div class="form-group">
        <label for="token-lifetime">Validità</label>
        <select id="token-lifetime" name="days" class="form-control">
            <?php foreach ($lifetimes as $days): ?>
                <option value="<?= h($days) ?>"><?= h($days) ?> giorni</option>
            <?php endforeach; ?>
        </select>
    </div>
    <?php if ($filesEnabled): ?>
    <div class="form-group">
        <label for="token-scope">Ambito del token</label>
        <select id="token-scope" name="scope" class="form-control">
            <option value="graphql">GraphQL (sola lettura dei dati)</option>
            <option value="files">Download documenti (solo file)</option>
        </select>
    </div>
    <?php endif; ?>
    <button class="btn btn-primary" type="submit">Genera token</button>
    <?= $this->Form->end() ?>
<?php else: ?>
    <p>La modalità sola lettura di CAPS impedisce di generare o revocare token.</p>
<?php endif; ?>
<?= $this->element('card-end') ?>

<?= $this->element('card-start', ['header' => 'I miei token']) ?>
<div class="table-responsive">
    <table class="table">
        <thead><tr><th>Nome</th><th>Ambito</th><th>Creato</th><th>Scadenza</th><th>Stato</th><th>Azioni</th></tr></thead>
        <tbody>
        <?php foreach ($tokens as $token): ?>
            <?php $active = $token->revoked_at === null && $token->expires_at > $now; ?>
            <tr>
                <td><?= h($token->label) ?></td>
                <td><?= h($token->scope) ?></td>
                <td><?= h($token->created->format('d/m/Y H:i')) ?></td>
                <td><?= h($token->expires_at->format('d/m/Y H:i')) ?></td>
                <td><?= $token->revoked_at !== null ? 'Revocato' : ($active ? 'Attivo' : 'Scaduto') ?></td>
                <td>
                    <?php if ($active && !$Caps['readonly']): ?>
                        <?= $this->Form->create(null, ['url' => ['action' => 'index'], 'type' => 'post',
                            'onsubmit' => "return confirm('Revocare definitivamente questo token?');"]) ?>
                        <input type="hidden" name="operation" value="revoke">
                        <input type="hidden" name="token_id" value="<?= h($token->id) ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger">Revoca</button>
                        <?= $this->Form->end() ?>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (count($tokens) === 0): ?>
            <tr><td colspan="6" class="text-muted">Non hai ancora generato token.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</div>
<?= $this->element('card-end') ?>

<?= $this->element('card-start', ['header' => 'Utilizzo di GraphQL']) ?>
<p>Endpoint: <code><?= h($endpoint) ?></code> (POST). Usa HTTPS e imposta il token nel tuo client
    come credenziale Bearer. Ad esempio, dopo avere impostato la variabile <code>TOKEN</code>:</p>
<pre class="bg-light p-3"><code>curl -fsS -X POST <?= h($endpoint) ?> \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"query":"{ apiVersion }"}'</code></pre>
<p>Risposta attesa: <code>{"data":{"apiVersion":"1"}}</code></p>
<p>Le analisi richiedono anche la configurazione della connessione analitica, che può usare le credenziali del database di CAPS oppure un utente dedicato in sola lettura.
    Consulta la <a href="https://github.com/Unipisa/caps/blob/graphql-mcp/docs/graphql.md" rel="noreferrer">documentazione GraphQL</a>.</p>
<?= $this->element('card-end') ?>

<?php if ($filesEnabled): ?>
<?= $this->element('card-start', ['header' => 'Download documenti e allegati']) ?>
<p>Genera un token con ambito download file, distinto dai token GraphQL e dalle autorizzazioni MCP.
    Leggi il campo <code>apiDownloadPath</code> nei metadati GraphQL, poi usa il token dedicato per una richiesta GET via HTTPS. Non inserire il token nell'URL.</p>
<p><a href="https://github.com/Unipisa/caps/blob/graphql-mcp/docs/graphql-parity-implementation.md" rel="noreferrer">Istruzioni ed esempi</a></p>
<?= $this->element('card-end') ?>
<?php endif; ?>

<?= $this->element('card-start', ['header' => 'MCP / ChatGPT']) ?>
<?php if ($mcpInfo !== null): ?>
    <p>Accesso in sola lettura tramite OAuth, riservato agli amministratori CAPS.</p>
    <dl>
        <dt>URL MCP</dt><dd><code><?= h($mcpInfo['url']) ?></code></dd>
        <dt>OAuth client ID</dt><dd><code><?= h($mcpInfo['clientId']) ?></code></dd>
        <dt>Autenticazione client</dt><dd><?= $mcpInfo['cimd'] ? 'CIMD (private_key_jwt)' : 'Client segreto statico' ?></dd>
        <dt>Redirect URI registrato</dt><dd><code><?= h($mcpInfo['redirectUri']) ?></code></dd>
    </dl>
    <ol>
        <li>In ChatGPT apri Plugins e aggiungi un server MCP personalizzato (oppure Impostazioni → App → Crea nella precedente interfaccia).</li>
        <?php if ($mcpInfo['cimd']): ?>
            <li>Indica l'URL MCP qui sopra e scegli OAuth con registrazione automatica CIMD, se richiesto.
                Non inserire un client ID o client secret manuale: ChatGPT si autentica con una firma digitale.</li>
        <?php else: ?>
            <li>Indica l'URL MCP qui sopra e scegli OAuth con il client ID indicato e il client secret
                fornito dal gestore dell'istanza.</li>
        <?php endif; ?>
        <li>Verifica che il redirect URI mostrato da ChatGPT coincida esattamente con quello indicato sopra.</li>
        <li>Accedi con il tuo account amministratore CAPS e autorizza l'accesso.</li>
        <li>In una chat seleziona l'app e chiedi di esplorare lo schema GraphQL o di eseguire un'analisi.</li>
    </ol>
    <p>Non utilizzare un token personale GraphQL come client secret. I dati restituiti dagli strumenti
        vengono trasmessi a ChatGPT.</p>
    <?php if (!$Caps['readonly']): ?>
        <?= $this->Form->create(null, ['url' => ['action' => 'index'], 'type' => 'post']) ?>
        <input type="hidden" name="operation" value="revoke_mcp">
        <button type="submit" class="btn btn-outline-danger">Revoca tutte le mie autorizzazioni MCP</button>
        <?= $this->Form->end() ?>
    <?php endif; ?>
<?php elseif ($mcpEnabled): ?>
    <p>MCP non configurato correttamente. Contatta il gestore dell'istanza.</p>
<?php else: ?>
    <p>MCP non abilitato su questa istanza. Il gestore può abilitarlo configurando CIMD per ChatGPT o un client OAuth statico.</p>
<?php endif; ?>
<p><a href="https://github.com/Unipisa/caps/blob/graphql-mcp/docs/mcp.md" rel="noreferrer">Configurazione del server MCP</a></p>
<?= $this->element('card-end') ?>
