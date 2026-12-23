<div class="ops-heading">
    <h2>Inbox activity</h2>
    <select id="ops-period" class="custom-select" aria-label="Activity period">
        <option value="1">Last 24 hours</option>
        <option value="7" selected>Last 7 days</option>
        <option value="30">Last 30 days</option>
    </select>
</div>
<div class="ops-summary">
    <section class="rq-panel ops-rate">
        <div class="ops-caption">Spam rate</div>
        <strong id="ops-rate">—</strong>
        <div id="ops-ratio" class="rq-sub"></div>
        <div class="ops-track"><div id="ops-meter"></div></div>
        <div class="rq-sub">Direct blocks as a share of inbox classifications.</div>
    </section>
    <section class="rq-panel">
        <h3>Top sender domains</h3>
        <div id="ops-domains"></div>
    </section>
    <section class="rq-panel">
        <h3>Top wildcard rules</h3>
        <div id="ops-wildcards"></div>
    </section>
</div>
<div class="ops-heading">
    <h2>Recent activity</h2>
    <a class="open-logs" href="#logs">View logs <i class="fas fa-arrow-right ml-1"></i></a>
</div>
<section class="rq-panel" id="ops-recent"></section>
