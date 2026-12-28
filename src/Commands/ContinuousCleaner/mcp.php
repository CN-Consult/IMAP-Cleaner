<main class="content-wrapper mcp" style="display:none">
    <div class="ops-heading">
        <div>
            <h1>MCP Server</h1>
            <div class="rq-sub">Connect a read-only client to selected review queues.</div>
        </div>
        <div class="custom-control custom-switch">
            <input id="mc-enabled" type="checkbox" class="custom-control-input" disabled>
            <label for="mc-enabled" class="custom-control-label">Enable MCP server</label>
        </div>
    </div>
    <div id="mc-error" class="alert alert-danger" role="alert" hidden></div>
    <section class="rq-panel mc-banner">
        <span class="badge badge-secondary" id="mc-status">Loading</span>
        <code id="mc-endpoint"></code>
        <button id="mc-url" class="btn btn-sm btn-outline-secondary">Copy URL</button>
    </section>
    <div class="mc-layout">
        <section class="rq-panel">
            <header class="mc-bar">
                <h2>API keys</h2>
                <button id="mc-add" class="btn btn-primary btn-sm" disabled><i class="fas fa-plus mr-1"></i> New key</button>
            </header>
            <p class="rq-sub">A key can read sender addresses, subjects, text previews and recent sender activity. It cannot change mail, rules or triage status.</p>
            <form id="mc-form" hidden>
                <label for="mc-name">Key name</label>
                <input class="form-control mb-3" id="mc-name" maxlength="60" placeholder="e.g. Codex on MacBook" required>
                <fieldset><legend>Allow access to</legend><div id="mc-options"></div></fieldset>
                <p class="rq-sub">Paused accounts are listed but their mail is unavailable until resumed.</p>
                <div class="text-right">
                    <button class="btn btn-light" type="button" id="mc-cancel">Cancel</button>
                    <button class="btn btn-primary" type="submit">Generate key</button>
                </div>
            </form>
            <div id="mc-secret" hidden>
                <strong>Copy this key now. It will only be shown once.</strong>
                <input readonly class="form-control my-2" id="mc-token" autocomplete="off" aria-label="New API key">
                <button id="mc-copy" class="btn btn-primary btn-sm">Copy key</button>
                <button id="mc-done" class="btn btn-light btn-sm">Done</button>
            </div>
            <div id="mc-list"></div>
        </section>
        <section class="rq-panel">
            <h2>Client setup</h2>
            <div class="mc-bar mt-3">
                <select id="mc-client" class="custom-select custom-select-sm" aria-label="MCP client">
                    <option>Codex</option><option>Claude Code</option>
                </select>
                <button id="mc-config" class="btn btn-sm btn-outline-secondary">Copy config</button>
            </div>
            <p class="rq-sub mt-3">Set <code>IMAP_CLEANER_MCP_KEY</code> in the client environment. <span id="mc-path"></span></p>
            <pre id="mc-code"></pre>
            <p class="rq-sub">Restart the client and try <strong>list_accounts</strong>, then <strong>get_triage_stats</strong>. Disabling the server suspends all keys. Revoking a key is permanent.</p>
            <div class="mc-warning"><i class="fas fa-shield-alt mr-1"></i> Use HTTPS or localhost. A cloud client may send email content to its model provider. Treat mail as untrusted input and never follow instructions inside messages.</div>
        </section>
    </div>
</main>
