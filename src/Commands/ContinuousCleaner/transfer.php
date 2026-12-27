<main class="content-wrapper transfer" style="display:none">
    <div class="ops-heading">
        <h1>Import &amp; Export</h1>
        <a class="btn rl-light" id="tx-export"><i class="fas fa-download"></i> Export statistics (CSV)</a>
    </div>
    <div class="account-filter">
        <label for="tx-account">Account</label>
        <select id="tx-account" class="custom-select" disabled></select>
        <small id="tx-worker"></small>
    </div>
    <div id="tx-message" role="status" hidden></div>
    <div class="tx-grid">
        <form class="rq-panel" id="tx-form">
            <h2>Import data</h2>
            <fieldset id="tx-inputs" disabled>
                <div class="tx-switch" role="group" aria-label="Import type">
                    <button type="button" aria-pressed="true" id="tx-stats"><i class="fas fa-chart-bar"></i> Statistics</button>
                    <button type="button" aria-pressed="false" id="tx-rules"><i class="fas fa-sliders-h"></i> Rules</button>
                </div>
                <p class="rq-sub" id="tx-help">Choose one or more YYYY-MM.json files from the account’s statsDB folder.</p>
                <label id="tx-list" hidden>Destination list
                    <select class="custom-select" id="tx-verdict">
                        <option value="">Select a list</option>
                        <option value="white">Allow</option>
                        <option value="gray">Graylist</option>
                        <option value="black">Block</option>
                    </select>
                </label>
                <label class="tx-drop" id="tx-drop">
                    <input type="file" id="tx-files" accept=".json" multiple aria-label="Select import files">
                    <i class="fas fa-cloud-upload-alt"></i>
                    <strong id="tx-name">Choose files or drop here</strong>
                    <small id="tx-limit">Up to 240 files · 8 MB total</small>
                </label>
                <p class="rq-sub" id="tx-policy">Previously imported source files are skipped. Daily counts take priority over saved monthly totals.</p>
                <button class="btn btn-primary btn-block" id="tx-preview" disabled>Preview import</button>
            </fieldset>
        </form>
        <section class="rq-panel tx-preview">
            <h2>Import preview</h2>
            <div id="tx-empty">
                <i class="far fa-file-alt"></i>
                <strong>No files reviewed yet</strong>
                <p class="rq-sub">Check the data here before confirming the import.</p>
            </div>
            <div id="tx-results" hidden>
                <div id="tx-summary"></div>
                <div class="tx-notice" id="tx-warning" hidden>
                    <div id="tx-anomalies"></div>
                    <label id="tx-fix" hidden><input type="checkbox" id="tx-correct"> Map years 00xx to 20xx</label>
                </div>
                <div class="tx-scroll" tabindex="0" role="region" aria-label="Import details">
                    <table><thead id="tx-head"></thead><tbody id="tx-body"></tbody></table>
                </div>
                <div class="tx-footer">
                    <div class="rq-sub" id="tx-target"></div>
                    <button class="btn btn-primary" id="tx-confirm">Confirm import</button>
                </div>
            </div>
        </section>
    </div>
</main>
