
var currentUpdateInterval = null;
let statsAccount;
let dashboardTarget;
let reviewAccount;
function showManualCount(count, account) {
    reviewAccount = account;
    $('.rq-count').text(count == null ? '' : count.toLocaleString());
}
const workerRows = Array.from(document.querySelectorAll('button.worker-row'));
function dashboardAccount() {
    return Number(workerRows.find(row => row.getAttribute('aria-pressed') === 'true')?.dataset.account) || undefined;
}

function workerProgress(worker) {
    if (worker.status === 'processing reviews') {
        const progress = worker.reviewProgress;
        if (!progress) return 'Checking quarantine';
        const {done, total} = progress;
        const label = {sync: 'Synchronizing quarantine', rules: 'Applying quarantine rules',
            moves: 'Quarantine moves this batch'}[progress.stage];
        return total ? label + ' · ' + formatProgress(done, total) : label;
    }
    if (worker.status === 'processing' && worker.progress) {
        return 'Scanning inbox · ' + formatProgress(worker.progress.done, worker.progress.total);
    }
    return worker.status;
}

function formatProgress(done, total) {
    const fraction = done.toLocaleString() + ' / ' + total.toLocaleString();
    if (!total) return fraction;
    const percent = Math.floor(100 * done / total);
    return fraction + ' (' + (done && !percent ? '<1' : percent) + '%)';
}

function refreshWorkers(data) {
    if (!data.workers) return data;
    let selected;
    for (const [index, worker] of data.workers.entries()) {
        const row = worker.account.id
            ? workerRows.find(item => Number(item.dataset.account) === worker.account.id)
            : workerRows[index];
        if (!row) continue;
        const age = worker.lastSuccessfulScan ? data.serverTime - worker.lastSuccessfulScan : null;
        row.querySelector('.worker-scan').textContent = age === null ? 'Never' : age + 's ago';
        const health = row.querySelector('.worker-health');
        health.dataset.health = worker.health;
        let label = worker.health === 'not responding' ? worker.health : workerProgress(worker);
        if (worker.nextScan && worker.status !== 'idle' && worker.health === 'warning') {
            label += ' · ' + Math.max(0, worker.nextScan - data.serverTime) + 's';
        }
        if (worker.dryRun) label = 'Dry run · ' + label;
        health.textContent = label.charAt(0).toUpperCase() + label.slice(1);
        health.title = worker.error?.reason || '';
        if (row.getAttribute('aria-pressed') === 'true') selected = worker;
    }
    return {...data, ...(selected || data.workers[0])};
}

function showHealth(selector, health) {
    const color = health === "paused" ? "secondary" : health === "healthy" ? "success" : health === "warning" ? "warning" : "danger";
    $(selector).text(health.toUpperCase()).closest('.info-box').find('.info-box-icon')
        .removeClass('bg-secondary bg-danger bg-warning bg-success').addClass('bg-' + color);
}

function updateDashboard() {
    $.ajax({
        url: "backend/status/",
        dataType: "json",
        timeout: 3000
    }).done(function(data) {
        const workers = (data.workers || [data]).filter(worker => worker.status !== 'paused');
        const healthy = workers.filter(worker => worker.health === 'healthy').length;
        showHealth('#system-health', data.health);
        $('#system-workers').text(!workers.length ? 'No active workers' : healthy + ' of ' + workers.length + (workers.length === 1 ? ' worker healthy' : ' workers healthy'));
        $('#dashboardRuntime').text(data.runtimeHuman);
        $('#ops-memory').text(data.memUsageHuman + (data.workers ? ' manager memory' : ' worker memory'));

        data = refreshWorkers(data);
        $("#ops-connection").text(data.lastConnection ? Math.max(0, data.serverTime - data.lastConnection) + 's ago' : 'No connection yet');
        $("#ops-connection-date").text(data.lastConnection ? new Date(data.lastConnection * 1000).toLocaleString() : '');
        const simulation = data.simulation;
        const summary = simulation && (simulation.white + ' allowed · ' + simulation.black + ' spam · ' +
            simulation.gray + ' graylist · ' + simulation.unknown + ' for simulated review');
        const warning = [data.databaseBusy && 'Database busy · Retrying · Showing last known worker status', data.locked && 'Accounts locked · Check the encryption password', data.dryRun && 'Dry run · Last completed scan', summary, data.error &&
            (data.error.reason + ' · ' + new Date(data.error.time * 1000).toLocaleString())].filter(Boolean).join(' — ');
        $("#ops-alert").prop('hidden', !warning).text(warning);

        const label = workerProgress(data);
        let state = label.charAt(0).toUpperCase() + label.slice(1);
        if (data.health === "not responding") {
            state = "Last heartbeat " + (data.serverTime - data.timestamp) + "s ago";
        } else if (data.nextScan !== null) {
            const countdown = Math.max(0, data.nextScan - data.serverTime);
            state += (data.status === "idle" ? " · Next scan in " : " · Retry in ") + countdown + "s";
        }
        if (data.status === 'idle' && data.progress) {
            state += ' · Inbox ' + formatProgress(data.progress.done, data.progress.total);
        }
        const syncing = data.status === 'processing reviews' && data.reviewProgress?.stage === 'sync';
        $('#quarantine-backlog').text(!syncing && data.quarantineRemaining
            ? data.quarantineRemaining.toLocaleString() + ' left to sync in quarantine' : '');
        const lastScan = data.lastSuccessfulScan === null ? "No successful scan yet"
            : "Last successful scan " + (data.serverTime - data.lastSuccessfulScan) + "s ago";
        showHealth('#worker-health', data.health);
        $('#worker-state').text(state);
        $('#last-scan').text(lastScan);
    }).fail(function() {
        showHealth('#system-health', 'unavailable');
        showHealth('#worker-health', 'unavailable');
        $('#system-workers').text('Cannot reach dashboard API');
        $('#worker-state, #quarantine-backlog, #last-scan, #ops-memory, #ops-connection-date').empty();
        $('#dashboardRuntime, #ops-connection').text('—');
    });
}

let pieToday=null;
let pieSevenDays = null;
let pieThirtyDays = null;
let monthChart = null;
let yearChart = null;
let decadeChart = null;

function initializeAllCharts()
{
    var pieOptions = {
        maintainAspectRatio : true,
        responsive : true,
        plugins: {
            title: {
                display: true,
                text: 'Today',
                position:'bottom'
            },
            legend: {
                position:'right',
                align:'start'
            }
        }
    };
    pieToday = new Chart($('#pieToday').get(0).getContext('2d'), {
        type: 'pie',
        options: structuredClone(pieOptions)
    });

    pieSevenDays = new Chart($('#pieSevenDays').get(0).getContext('2d'), {
        type: 'pie',
        options: structuredClone(pieOptions)
    });
    pieSevenDays.options.plugins.title.text = "Last 7 days";

    pieThirtyDays = new Chart($('#pieThirtyDays').get(0).getContext('2d'), {
        type: 'pie',
        options: structuredClone(pieOptions)
    });
    pieThirtyDays.options.plugins.title.text = "Last 30 days";


    let stackedMonthBarChartCanvas = $('#barChartMonth').get(0).getContext('2d')

    let stackedBarChartOptions = {
        responsive              : true,
        maintainAspectRatio     : true,
        plugins: {
            title: {
                display: true,
                text: 'TITLE',
                position: 'bottom'
            }
        },
        scales: {
            y:{
                stacked: true
            },
            x: {
                stacked:true
                //type: 'time',
            }
        }
    }

    monthChart = new Chart(stackedMonthBarChartCanvas, {
        type: 'bar',
        options: stackedBarChartOptions
    });

    let stackedYearBarChartCanvas = $('#barChartYear').get(0).getContext('2d')
    yearChart = new Chart(stackedYearBarChartCanvas, {
        type: 'bar',
        options: stackedBarChartOptions
    });

    decadeChart = new Chart(document.getElementById('barChartDecade'), {
        type: 'bar',
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: {mode: 'index', intersect: false},
            scales: {
                x: {stacked: true, ticks: {autoSkip: false, callback(value) {
                    const year = this.getLabelForValue(value);
                    return this.chart.data.datasets[0]?.data[value] === null ? [year, '—'] : year;
                }}},
                y: {stacked: true, beginAtZero: true, ticks: {precision: 0}}
            },
            plugins: {tooltip: {callbacks: {
                footer: items => 'Total: ' + items.reduce((sum, item) => sum + item.parsed.y, 0).toLocaleString()
            }}}
        }
    });

}

function updateMailBoxOverviewData(_firstLoad=false)
{
    const account = statsAccount;
    $.ajax({
        url: "backend/stats/overview/",
        data: {account},
        dataType: "json",
    }).done(function(_data) {

        if (account !== statsAccount) return;
        //basic config that is reused for every pie chart
        var pieData  = {
            labels: [
                'Blacklisted',
                'Graylisted',
                'Unknown',
                'Whitelisted'
            ],
            datasets: [
                {
                    data: [],
                    backgroundColor : ['#f56954', '#d2d6de', '#f39c12','#00a65a'],
                }
            ]
        };

        var updateMode = 'show';
        if (!_firstLoad) updateMode = 'resize';

        pieData.datasets[0].data=_data.today;
        pieToday.data = pieData;
        pieToday.update(updateMode);

        pieData.datasets[0].data=_data.lastSevenDays;
        pieSevenDays.data = pieData;
        pieSevenDays.update(updateMode);

        pieData.datasets[0].data=_data.lastThirtyDays
        pieThirtyDays.data = pieData;
        pieThirtyDays.update(updateMode);
    });
}

var currentYearYear=(new Date()).getFullYear();
var currentMonthYear=(new Date()).getFullYear();
var currentMonthMonth=(new Date()).getMonth()+1;
if (currentMonthMonth<10) currentMonthMonth="0"+currentMonthMonth;

function updateMailboxMonthData(_firstLoad=false)
{
    const account = statsAccount;
    $.ajax({
        url: "backend/stats/month/",
        dataType: "json",
        data:{
            account,
            month:currentMonthYear+"-"+currentMonthMonth
        }
    }).done(function(_data) {

        if (account !== statsAccount) return;
        monthChart.data = {
            labels:_data.labels,
            datasets:[{
                label:'Blacklisted',
                backgroundColor: '#f56954',
                data:_data.mails_blacklisted
            },{
                label:'Graylisted',
                backgroundColor: '#d2d6de',
                data:_data.mails_graylisted
            },{
                label:'Unknown',
                backgroundColor:'#f39c12',
                data:_data.mails_unknown
            },{
                label:'Whitelisted',
                backgroundColor: '#00a65a',
                data:_data.mails_whitelisted
            }]
        };
        monthChart.options.plugins.title.text=_data.monthName;

        let updateMode = 'show';
        if (!_firstLoad) updateMode = 'resize';
        monthChart.update(updateMode);
    });

}

function monthNext()
{
    currentMonthMonth=currentMonthMonth*1+1;
    if (currentMonthMonth>12) {
        currentMonthYear++;
        currentMonthMonth=1;
    }
    if (currentMonthMonth<10) currentMonthMonth="0"+currentMonthMonth;
    console.log(currentMonthYear,currentMonthMonth);
    updateMailboxMonthData(true);
}

function monthPrev()
{
    currentMonthMonth=currentMonthMonth*1-1;
    if (currentMonthMonth<1) {
        currentMonthYear--;
        currentMonthMonth="12";
    }
    if (currentMonthMonth<10) currentMonthMonth="0"+currentMonthMonth;
    console.log(currentMonthYear,currentMonthMonth);
    updateMailboxMonthData(true);
}

function yearlyBars(values) {
    return {
        labels: values.labels,
        datasets: [
            {label:'Blacklisted', backgroundColor:'#f56954', data:values.mails_blacklisted},
            {label:'Graylisted', backgroundColor:'#d2d6de', data:values.mails_graylisted},
            {label:'Unknown', backgroundColor:'#f39c12', data:values.mails_unknown},
            {label:'Whitelisted', backgroundColor:'#00a65a', data:values.mails_whitelisted}
        ]
    };
}

function updateMailboxYearData(firstLoad = true) {
    const account = statsAccount;
    const year = currentYearYear;
    $.getJSON('backend/stats/year/', {account, year}).done(data => {
        if (account !== statsAccount || year !== currentYearYear) return;
        const mode = firstLoad ? 'show' : 'resize';
        yearChart.data = yearlyBars(data);
        yearChart.options.plugins.title.text = year;
        yearChart.update(mode);
        decadeChart.data = yearlyBars(data.annual);
        $('#annual-range').text((year - 9) + ' – ' + year);
        decadeChart.update(mode);
    });
}
function yearNext()
{
    currentYearYear++;
    updateMailboxYearData(true);
}
function yearPrev()
{
    currentYearYear--;
    updateMailboxYearData(true);
}
//initialize all needed handlers, etc.
$(document).ready(function() {

    initializeAllCharts();

    $('[data-chart]').on('click', function () {
        const parent = this.closest('[data-stats-account]');
        statsAccount = Number(parent.dataset.statsAccount) || undefined;
        $('.stats-label').text(parent.dataset.label);
    });
    workerRows.forEach(row => row.addEventListener('click', () => {
        workerRows.forEach(item => item.setAttribute('aria-pressed', String(row === item)));
        showManualCount(null, dashboardAccount());
        $('#worker-label').text(row.querySelector('strong').textContent);
        $('#worker-email').text(row.querySelector('small').textContent);
        updateDashboard();
        $(document).trigger('worker-selected');
    }));

    //handle general menu activation/deactivation
    $(".nav-sidebar li.nav-item:not(.menu-open) a.nav-link ").on("click",function(event){
       $(".nav-sidebar a.nav-link").removeClass("active");
       $(this).addClass("active");
       //we stop the current updater because we will now get a new one
       window.clearInterval(currentUpdateInterval);
    });


    $("#dashboardNavLink").on("click",function() {
        console.log("Dashboard link clicked!");
        updateDashboard();
        currentUpdateInterval = window.setInterval(updateDashboard,1000);
    });

    $("[data-nav-item]").on("click",function() {
        dashboardTarget = $('.dashboard').is(':visible') ? dashboardAccount() : undefined;
        let navItem = $(this).attr("data-nav-item");
        console.log("data-nav-item click",navItem);
        $(".content-wrapper").hide();
        $(".content-wrapper."+navItem).show();
    });



    $('[data-chart=mailboxOverview]').on("click",function(){
        updateMailBoxOverviewData(true);
        currentUpdateInterval = window.setInterval(updateMailBoxOverviewData,1000);
    });

    $('[data-chart=mailboxMonthStats]').on("click",function(){
        updateMailboxMonthData(true);
        currentUpdateInterval = window.setInterval(updateMailboxMonthData,10*1000);
    });

    $('[data-chart=mailboxYearStats]').on("click",function(){
        updateMailboxYearData(true);
        currentUpdateInterval = window.setInterval(updateMailboxYearData,60*1000);
    });


    $('#monthNext').on('click',monthNext);
    $('#monthPrev').on('click',monthPrev);
    $('#yearNext').on('click',yearNext);
    $('#yearPrev').on('click',yearPrev);


    if (document.body.dataset.empty === '1') return;
    //finally update the Dashboard so that we see something
    updateDashboard();
    currentUpdateInterval = window.setInterval(updateDashboard,1000);

});