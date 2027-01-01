<main class="content-wrapper reviews" style="display:none">
    <div class="rq-heading">
        <div>
            <h1>Review queue</h1>
            <div class="rq-sub" id="rq-stats">Loading messages…</div>
        </div>
        <button class="btn btn-light border" id="rq-refresh" aria-label="Refresh reviews"><i class="fas fa-sync-alt"></i></button>
    </div>
    <div class="account-filter">
        <label for="rq-account">Account</label>
        <select id="rq-account" class="custom-select" disabled></select>
        <small id="rq-worker"></small>
    </div>
    <div class="alert alert-info" id="rq-dry" hidden></div>
    <div id="rq-feedback" role="status" hidden></div>
    <div class="rq-grid" id="rq-grid" hidden>
        <section class="rq-panel rq-left" aria-label="Message groups">
            <div class="rq-switch" role="group" aria-label="Group by">
                <button data-group="sender" aria-pressed="true">Sender</button>
                <button data-group="domain" aria-pressed="false">Domain</button>
            </div>
            <div class="rq-tools">
                <select id="rq-state-filter" class="custom-select custom-select-sm" aria-label="Filter by triage status">
                    <option value="">All statuses</option>
                    <option value="needs-triage">Needs triage</option>
                    <option value="in-triage">In triage</option>
                    <option value="needs-manual-triage">Needs manual triage</option>
                </select>
                <select id="rq-sort" class="custom-select custom-select-sm" aria-label="Sort groups">
                    <option value="queue">Queue order</option>
                    <option value="most">Most messages first</option>
                    <option value="fewest">Fewest messages first</option>
                </select>
                <div class="input-group input-group-sm">
                    <input id="rq-filter" type="text" role="searchbox" class="form-control" placeholder="Filter by domain" aria-label="Domain and subdomains" autocomplete="off" spellcheck="false">
                    <div class="input-group-append">
                        <button id="rq-clear" class="btn btn-light border" aria-label="Clear domain filter" disabled><i class="fas fa-times"></i></button>
                    </div>
                </div>
                <small id="rq-found" role="status" hidden></small>
            </div>
            <div class="rq-pages" id="rq-browse" hidden>
                <button id="rq-back" aria-label="Previous groups"><i class="fas fa-chevron-left"></i></button>
                <span id="rq-range"></span>
                <button id="rq-forward" aria-label="Next groups"><i class="fas fa-chevron-right"></i></button>
            </div>
            <div id="rq-groups"></div>
            <select id="rq-mobile" class="custom-select" aria-label="Select group"></select>
        </section>
        <section id="rq-message" class="rq-panel rq-message" aria-label="Current message">
            <div class="rq-head">
                <div class="rq-avatar" aria-hidden="true"></div>
                <div class="rq-identity"><strong id="rq-sender"></strong><div id="rq-date" class="rq-sub"></div></div>
                <div class="rq-pages">
                    <button id="rq-prev" aria-label="Previous message"><i class="fas fa-chevron-left"></i></button>
                    <span id="rq-position"></span>
                    <button id="rq-next" aria-label="Next message"><i class="fas fa-chevron-right"></i></button>
                </div>
            </div>
            <h2 id="rq-subject"></h2>
            <div class="rq-preview">
                <div class="rq-label"><i class="fas fa-align-left mr-1"></i> Text preview</div>
                <div id="rq-text" dir="auto"></div>
            </div>
            <div class="rq-triage">
                <div class="d-flex align-items-center flex-wrap">
                    <span id="rq-state" class="badge"></span>
                    <small id="rq-edited" class="rq-sub mx-2"></small>
                    <button class="btn btn-link btn-sm ml-auto" id="rq-edit" aria-expanded="false" aria-controls="rq-editor">Edit status</button>
                </div>
                <div id="rq-note"></div>
                <form id="rq-editor" hidden>
                    <label for="rq-state-input">Triage status for this message</label>
                    <select class="custom-select custom-select-sm" id="rq-state-input">
                        <option value="needs-triage">Needs triage</option>
                        <option value="in-triage">In triage</option>
                        <option value="needs-manual-triage">Needs manual triage</option>
                    </select>
                    <label for="rq-reason">Reason (optional)</label>
                    <textarea id="rq-reason" class="form-control form-control-sm" rows="2" maxlength="500"></textarea>
                    <div class="text-right mt-2">
                        <button class="btn btn-sm btn-light" id="rq-cancel" type="button">Cancel</button>
                        <button class="btn btn-sm btn-primary" type="submit">Save status</button>
                    </div>
                </form>
            </div>
            <div class="rq-once" id="rq-once">
                <button id="rq-allow-once" data-choice="allow:once" title="Return to inbox and mark as read"><i class="fas fa-inbox"></i> <span id="rq-allow-label">Release once</span></button>
                <button data-choice="gray:once"><i class="fas fa-filter"></i> Graylist once</button>
                <button data-choice="spam:once"><i class="fas fa-ban"></i> Spam once</button>
                <button id="rq-later" data-choice="later"><i class="far fa-clock"></i> Later</button>
            </div>
            <div class="rq-sub" id="rq-release">One-time release marks this message as read.</div>
            <div id="rq-rules">
                <h3>Create a rule</h3>
                <div id="rq-scopes"></div>
                <div class="rq-verdicts">
                    <button data-verdict="white"><i class="fas fa-check"></i> Allow</button>
                    <button data-verdict="gray"><i class="fas fa-filter"></i> Graylist</button>
                    <button data-verdict="black"><i class="fas fa-ban"></i> Block</button>
                </div>
                <div class="rq-apply">
                    <span id="rq-impact" aria-live="polite"></span>
                    <button type="button" class="btn btn-primary" id="rq-save" disabled>Apply rule</button>
                </div>
            </div>
        </section>
    </div>
    <section id="rq-empty" class="rq-panel text-center p-5" hidden>
        <i class="far fa-check-circle fa-3x text-success mb-3"></i>
        <h2 id="rq-empty-title">All caught up</h2>
        <p class="rq-sub" id="rq-empty-message">New messages will appear here after the next scan.</p>
    </section>
</main>
