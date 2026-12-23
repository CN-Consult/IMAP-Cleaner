
var currentUpdateInterval = null;

function updateDashboard()
{
    //console.log("Updating dashboard...");
    $.ajax({
        url: "backend/status/",
        dataType: "json"
    }).done(function(_data) {
        //console.log("Status loaded:",_data);
        $("#dashboardNumberOfAccounts").html(_data.numAccounts);
        if (_data.memUsage < 701943040) $("#dashboardMemoryUsage .info-box-icon").removeClass(["bg-danger","bg-warning","bg-success"]).addClass("bg-success");
        else if (_data.memUsage < 151943040) $("#dashboardMemoryUsage .info-box-icon").removeClass(["bg-danger","bg-warning","bg-success"]).addClass("bg-warning");
        else $("#dashboardMemoryUsage .info-box-icon").removeClass(["bg-danger","bg-warning","bg-success"]).addClass("bg-danger");
        $("#dashboardMemoryUsage .info-box-number").html(_data.memUsageHuman);
        $("#dashboardRuntime").html(_data.runtimeHuman);
        //update the status with colors
        if (Date.now()/1000-_data.timestamp > 10)
        { //status is busy
            $("#dashboardStatus .info-box-icon").removeClass(["bg-danger","bg-warning","bg-success"]).addClass("bg-danger");
            $("#dashboardStatus .info-box-number").html("NOT RESPONDING <small>("+_data.status+")</small>");
        }
        else if (Date.now()/1000-_data.timestamp > 5)
        { //status is busy
            $("#dashboardStatus .info-box-icon").removeClass(["bg-danger","bg-warning","bg-success"]).addClass("bg-warning");
            $("#dashboardStatus .info-box-number").html("BUSY <small>("+_data.status+")</small>");
        }
        else
        {
            $("#dashboardStatus .info-box-icon").removeClass(["bg-danger","bg-warning","bg-success"]).addClass("bg-success");
            $("#dashboardStatus .info-box-number").html("GOOD <small>("+_data.status+")</small>");
        }
    });
}

let pieToday=null;
let pieSevenDays = null;
let pieThirtyDays = null;
let monthChart = null;
let yearChart = null;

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

}

function updateMailBoxOverviewData(_firstLoad=false)
{
    $.ajax({
        url: "backend/stats/overview",
        dataType: "json",
    }).done(function(_data) {

        console.log(_data);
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
    $.ajax({
        url: "backend/stats/month",
        dataType: "json",
        data:{
            month:currentMonthYear+"-"+currentMonthMonth
        }
    }).done(function(_data) {

        console.log(_data);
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

function updateMailboxYearData(_firstLoad=true)
{
    $.ajax({
        url: "backend/stats/year",
        dataType: "json",
        data:{
            year:currentYearYear
        }
    }).done(function(_data) {

        console.log(_data);
        yearChart.data = {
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
        yearChart.options.plugins.title.text=currentYearYear;

        let updateMode = 'show';
        if (!_firstLoad) updateMode = 'resize';
        yearChart.update(updateMode);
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
        let navItem = $(this).attr("data-nav-item");
        console.log("data-nav-item click",navItem);
        $(".content-wrapper").hide();
        $(".content-wrapper."+navItem).show();
    });



    $("#mailboxOverview").on("click",function(){
        updateMailBoxOverviewData(true);
        currentUpdateInterval = window.setInterval(updateMailBoxOverviewData,1000);
    });

    $("#mailboxMonthStats").on("click",function(){
        updateMailboxMonthData(true);
        currentUpdateInterval = window.setInterval(updateMailboxMonthData,10*1000);
    });

    $("#mailboxYearStats").on("click",function(){
        updateMailboxYearData(true);
        currentUpdateInterval = window.setInterval(updateMailboxYearData,60*1000);
    });


    $('#monthNext').on('click',monthNext);
    $('#monthPrev').on('click',monthPrev);
    $('#yearNext').on('click',yearNext);
    $('#yearPrev').on('click',yearPrev);


    //finally update the Dashboard so that we see something
    updateDashboard();
    currentUpdateInterval = window.setInterval(updateDashboard,1000);

});