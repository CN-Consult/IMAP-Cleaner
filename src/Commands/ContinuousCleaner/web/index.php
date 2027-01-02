<?php

$csrf = require __DIR__.'/../access.php';

use ImapCleaner\Version;

require_once __DIR__.'/../../../../vendor/autoload.php';
header('Cache-Control: no-store');
$status = json_decode(file_get_contents(__DIR__."/../../../../data/status.json"));
?>
<!DOCTYPE html>
<!--
This is a starter template page. Use this page to start your new project from
scratch. This page gets rid of all links and provides the needed markup only.
-->
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= $csrf ?>">
    <title>Inbox Cleaner Dashboard</title>

    <!-- Font Awesome Icons -->
    <link rel="stylesheet" href="adminlte/plugins/fontawesome-free/css/all.min.css">
    <!-- Theme style -->
    <link rel="stylesheet" href="adminlte/css/adminlte.min.css">

    <link rel="stylesheet" href="dashboard.css?v=<?= hash_file('crc32b', __DIR__.'/dashboard.css') ?>">
    <link rel="stylesheet" href="rules.css?v=<?= hash_file('crc32b', __DIR__.'/rules.css') ?>">
    <link rel="stylesheet" href="activity.css?v=<?= hash_file('crc32b', __DIR__.'/activity.css') ?>">
    <link rel="stylesheet" href="transfer.css?v=<?= hash_file('crc32b', __DIR__.'/transfer.css') ?>">
    <link rel="stylesheet" href="settings.css?v=<?= hash_file('crc32b', __DIR__.'/settings.css') ?>">
</head>
<body class="hold-transition sidebar-mini" data-empty="<?= empty($status->accounts) ? '1' : '0' ?>">
<div class="wrapper">

    <!-- Navbar -->
    <nav class="main-header navbar navbar-expand navbar-white navbar-light">
        <!-- Left navbar links -->
        <ul class="navbar-nav">
            <li class="nav-item">
                <a class="nav-link" data-widget="pushmenu" href="#" role="button"><i class="fas fa-bars"></i></a>
            </li>
            <li class="nav-item">
                <a href="#reviews" class="nav-link rq-link"><i class="fas fa-inbox mr-1"></i> Review queue <span class="badge badge-primary rq-count" title="Manual reviews"></span></a>
            </li>
        </ul>

        <!-- Right navbar links -->
        <ul class="navbar-nav ml-auto">
            <li class="nav-item">
                <form method="post" action="/">
                    <input type="hidden" name="csrf" value="<?= $csrf ?>">
                    <button name="logout" value="1" class="btn nav-link">Sign out</button>
                </form>
            </li>

            <li class="nav-item">
                <a class="nav-link" data-widget="fullscreen" href="#" role="button">
                    <i class="fas fa-expand-arrows-alt"></i>
                </a>
            </li>
        </ul>
    </nav>
    <!-- /.navbar -->

    <!-- Main Sidebar Container -->
    <aside class="main-sidebar sidebar-dark-primary elevation-4">
        <!-- Brand Logo -->
        <a href="/" class="brand-link">
            <!--<img src="dist/img/AdminLTELogo.png" alt="AdminLTE Logo" class="brand-image img-circle elevation-3" style="opacity: .8">-->
            <span class="brand-text font-weight-light">Inbox Cleaner</span>
        </a>

        <!-- Sidebar -->
        <div class="sidebar">
            <!-- Sidebar Menu -->
            <nav class="mt-2">
                <ul class="nav nav-pills nav-sidebar nav-child-indent nav-flat flex-column" data-widget="treeview" role="menu" data-accordion="false">
                    <!-- Add icons to the links using the .nav-icon class
                         with font-awesome or any other icon font library -->
                    <li class="nav-item">
                        <a id="dashboardNavLink" href="#" class="nav-link active" data-nav-item="dashboard">
                            <i class="nav-icon fas fa-tachometer-alt"></i>
                            <p>
                                Dashboard

                            </p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a id="reviewNav" href="#reviews" class="nav-link" data-nav-item="reviews">
                            <i class="nav-icon fas fa-inbox"></i>
                            <p>Review queue <span class="right badge badge-primary rq-count" title="Manual reviews"></span></p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a id="rulesNav" href="#rules" class="nav-link" data-nav-item="rules">
                            <i class="nav-icon fas fa-sliders-h"></i>
                            <p>Rules</p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a id="campaignsNav" href="#campaigns" class="nav-link" data-nav-item="rules">
                            <i class="nav-icon fas fa-project-diagram"></i>
                            <p>Campaigns</p>
                        </a>
                    </li>
                    <?php foreach ($status->accounts ?? [] as $account) : ?>
                    <li class="nav-item menu-open" data-stats-account="<?= (int) $account->id ?>" data-label="<?= htmlspecialchars($account->accountName.' · '.$account->email) ?>">
                        <a href="#" class="nav-link">
                            <i class="nav-icon fas fa-envelope"></i>
                            <p>
                                <?php echo htmlspecialchars($account->accountName); ?>
                                <i class="right fas fa-angle-left"></i>
                            </p>
                        </a>
                        <ul class="nav nav-treeview">
                            <li class="nav-item">
                                <a data-chart="mailboxOverview" href="#" class="nav-link" data-nav-item="mailbox-overview">
                                    <i class="fas fa-chart-pie nav-icon"></i>
                                    <p>Overview</p>
                                </a>
                            </li>
                            <li class="nav-item">
                                <a data-chart="mailboxMonthStats" href="#" class="nav-link" data-nav-item="mailbox-month">
                                    <i class="far fa-chart-bar nav-icon"></i>
                                    <p>Monthly Stats</p>
                                </a>
                            </li>
                            <li class="nav-item">
                                <a data-chart="mailboxYearStats" href="#" class="nav-link" data-nav-item="mailbox-year">
                                    <i class="far fa-chart-bar nav-icon"></i>
                                    <p>Yearly Stats</p>
                                </a>
                            </li>
                        </ul>
                    </li>
                    <?php endforeach; ?>
                    <li class="nav-item">
                        <a href="#transfer" id="transferNav" class="nav-link" data-nav-item="transfer">
                            <i class="nav-icon fas fa-exchange-alt"></i>
                            <p>Import &amp; Export</p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="#logs" id="logsNav" class="nav-link" data-nav-item="logs">
                            <i class="nav-icon fas fa-file-medical-alt"></i>
                            <p>Logs</p>
                        </a>
                    </li>
                    <li class="nav-header">SETTINGS</li>
                    <li class="nav-item">
                        <a href="#accounts" id="accountsNav" class="nav-link" data-nav-item="settings">
                            <i class="nav-icon fas fa-user-cog"></i><p>Accounts</p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="#mcp" id="mcpNav" class="nav-link" data-nav-item="mcp">
                            <i class="nav-icon fas fa-plug"></i><p>MCP Server</p>
                        </a>
                    </li>
                </ul>
            </nav>
            <!-- /.sidebar-menu -->
        </div>
        <!-- /.sidebar -->
    </aside>

    <!-- Content Wrapper. Contains page content -->
    <div class="content-wrapper dashboard">
        <div class="ops-heading">
            <h1>Dashboard</h1>
            <select id="ops-period" class="custom-select" aria-label="Activity period">
                <option value="1">Last 24 hours</option>
                <option value="7" selected>Last 7 days</option>
                <option value="30">Last 30 days</option>
            </select>
        </div>
        <section class="status-cards global-status" aria-label="All monitored accounts">
            <div class="info-box">
                <span class="info-box-icon bg-secondary elevation-1"><i class="fas fa-heartbeat"></i></span>
                <div class="info-box-content">
                    <span class="info-box-text">Inbox Cleaner Health</span>
                    <span id="system-health" class="info-box-number">—</span>
                    <small id="system-workers"></small>
                </div>
            </div>
            <div class="info-box">
                <span class="info-box-icon bg-info elevation-1"><i class="fas fa-clock"></i></span>
                <div class="info-box-content">
                    <span class="info-box-text">Runtime</span>
                    <span id="dashboardRuntime" class="info-box-number">—</span>
                    <small id="ops-memory"></small>
                </div>
            </div>
            <div class="info-box">
                <span class="info-box-icon bg-warning elevation-1"><i class="fas fa-inbox"></i></span>
                <div class="info-box-content">
                    <span class="info-box-text">Total in quarantine</span>
                    <span id="total-reviews" class="info-box-number">—</span>
                    <small id="total-accounts"></small>
                </div>
            </div>
            <div class="info-box">
                <span class="info-box-icon bg-danger elevation-1"><i class="fas fa-shield-alt"></i></span>
                <div class="info-box-content">
                    <span class="info-box-text">Spam blocked</span>
                    <span id="total-blocked" class="info-box-number">—</span>
                    <small id="total-scanned"></small>
                </div>
            </div>
        </section>
        <div id="ops-unavailable" class="alert alert-secondary" role="status" hidden></div>
        <?php if (count($status->accounts ?? []) > 1) : ?>
        <section class="rq-panel worker-list" aria-label="Monitored accounts">
            <div class="worker-row worker-head">
                <span>Account</span><span>Worker</span><span>Last scan</span><span>Reviews</span><span>Spam rate</span>
            </div>
            <?php foreach ($status->accounts as $index => $account) : ?>
            <button type="button" class="worker-row" data-account="<?= (int) $account->id ?>"
                    aria-pressed="<?= $index === 0 ? 'true' : 'false' ?>">
                <span><strong><?= htmlspecialchars($account->accountName) ?></strong>
                    <small><?= htmlspecialchars($account->email) ?></small></span>
                <span class="worker-health">Starting</span>
                <span class="worker-scan" data-title="Last scan">—</span>
                <span class="worker-reviews" data-title="Reviews">—</span>
                <span class="worker-rate" data-title="Spam rate">—</span>
            </button>
            <?php endforeach; ?>
        </section>
        <?php endif; ?>
        <div class="ops-heading account-heading">
            <div>
                <h2 id="worker-label"><?= htmlspecialchars($status->accounts[0]->accountName ?? '') ?></h2>
                <div class="rq-sub" id="worker-email"><?= htmlspecialchars($status->accounts[0]->email ?? '') ?></div>
            </div>
            <a href="#reviews" class="btn btn-primary rq-link"><i class="fas fa-inbox mr-1"></i> Review queue</a>
        </div>
        <div id="ops-alert" class="alert alert-warning" role="alert" hidden></div>
        <section class="status-cards" aria-labelledby="worker-label">
            <div class="info-box">
                <span class="info-box-icon bg-secondary elevation-1"><i class="fas fa-cog"></i></span>
                <div class="info-box-content">
                    <span class="info-box-text">Worker status</span>
                    <span id="worker-health" class="info-box-number">—</span>
                    <small id="worker-state"></small>
                    <small id="quarantine-backlog"></small>
                    <small id="last-scan"></small>
                </div>
            </div>
            <div class="info-box">
                <span class="info-box-icon bg-blue elevation-1"><i class="fas fa-plug"></i></span>
                <div class="info-box-content">
                    <span class="info-box-text">Last IMAP connection</span>
                    <span id="ops-connection" class="info-box-number">—</span>
                    <small id="ops-connection-date"></small>
                </div>
            </div>
            <a href="#reviews" id="manual-reviews" class="info-box rq-link" data-state="needs-manual-triage">
                <span class="info-box-icon bg-secondary elevation-1"><i class="fas fa-user-check" aria-hidden="true"></i></span>
                <span class="info-box-content">
                    <span class="info-box-text">Manual Reviews</span>
                    <span id="ops-pending" class="info-box-number">—</span>
                    <small id="ops-triage"></small>
                    <small id="ops-queued"></small>
                </span>
            </a>
            <div class="info-box">
                <span class="info-box-icon bg-teal elevation-1"><i class="fas fa-sliders-h"></i></span>
                <div class="info-box-content">
                    <span class="info-box-text">Active rules</span>
                    <span id="ops-rules" class="info-box-number">—</span>
                    <small id="ops-wildcard-count"></small>
                </div>
            </div>
        </section>
        <?php require __DIR__.'/../activity.php'; ?>
    </div>

    <?php require __DIR__.'/../reviews.php'; ?>
    <?php require __DIR__.'/../rules.php'; ?>
    <div class="content-wrapper mailbox-overview" style="display:none">
        <!-- Content Header (Page header) -->
        <section class="content-header">
            <div class="container-fluid">
                <div class="row mb-2">
                    <div class="col-sm-6">
                        <h1>Overview</h1><div class="rq-sub stats-label"></div>
                    </div>
                    <div class="col-sm-6">
                        <ol class="breadcrumb float-sm-right">
                            <li class="breadcrumb-item"><a href="#">Home</a></li>
                            <li class="breadcrumb-item active">Overview</li>
                        </ol>
                    </div>
                </div>
            </div><!-- /.container-fluid -->
        </section>

        <!-- Main content -->
        <section class="content">
            <div class="container-fluid">
                <div class="row">
                    <div class="col">
                        <div class="card card-primary">
                            <div class="card-body">
                                <div class="chart">
                                    <canvas id="pieToday" style="min-height: 250px; height: 250px; max-height: 250px; max-width: 100%;"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col">
                        <div class="card card-primary">
                            <div class="card-body">
                                <div class="chart">
                                    <canvas id="pieSevenDays" style="min-height: 250px; height: 250px; max-height: 250px; max-width: 100%;"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col">
                        <div class="card card-primary">
                            <div class="card-body">
                                <div class="chart">
                                    <canvas id="pieThirtyDays" style="min-height: 250px; height: 250px; max-height: 250px; max-width: 100%;"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <!-- /.row -->
            </div><!-- /.container-fluid -->
        </section>
        <!-- /.content -->
    </div>
    <!-- /.content-wrapper -->

    <div class="content-wrapper mailbox-month" style="display:none">
        <!-- Content Header (Page header) -->
        <section class="content-header">
            <div class="container-fluid">
                <div class="row mb-2">
                    <div class="col-sm-6">
                        <h1>Monthly Stats</h1><div class="rq-sub stats-label"></div>
                    </div>
                    <div class="col-sm-6">
                        <ol class="breadcrumb float-sm-right">
                            <li class="breadcrumb-item"><a href="#">Home</a></li>
                            <li class="breadcrumb-item active">Month-Stats</li>
                        </ol>
                    </div>
                </div>
            </div><!-- /.container-fluid -->
        </section>

        <!-- Main content -->
        <section class="content">
            <div class="container-fluid">
                <div class="row">
                    <div class="col">
                        <div class="card card-primary">
                            <div class="card-body">
                                <div class="chart">
                                    <canvas id="barChartMonth" style="min-height: 250px; height: 250px; max-height: 250px; max-width: 100%;"></canvas>
                                </div>
                                <a id="monthPrev" class="carousel-control-prev" href="#" style="color:black; width:16px;"role="button" data-slide="prev">
                                    <i class="fas fa-chevron-circle-left"></i>
                                    <span class="sr-only">Previous</span>
                                </a>
                                <a id="monthNext" class="carousel-control-next" href="#" style="color:black; width:16px;" role="button" data-slide="next">
                                    <i class="fas fa-chevron-circle-right"></i>
                                    <span class="sr-only">Next</span>
                                </a>
                            </div>

                        </div>
                    </div>
                </div>
                <!-- /.row -->
            </div><!-- /.container-fluid -->
        </section>
        <!-- /.content -->
    </div>

    <div class="content-wrapper mailbox-year" style="display:none">
        <!-- Content Header (Page header) -->
        <section class="content-header">
            <div class="container-fluid">
                <div class="row mb-2">
                    <div class="col-sm-6">
                        <h1>Yearly Stats</h1><div class="rq-sub stats-label"></div>
                    </div>
                    <div class="col-sm-6">
                        <ol class="breadcrumb float-sm-right">
                            <li class="breadcrumb-item"><a href="#">Home</a></li>
                            <li class="breadcrumb-item active">Year-Stats</li>
                        </ol>
                    </div>
                </div>
            </div><!-- /.container-fluid -->
        </section>

        <!-- Main content -->
        <section class="content">
            <div class="container-fluid">
                <div class="row">
                    <div class="col">
                        <div class="card card-primary">
                            <div class="card-body">
                                <div class="chart">
                                    <canvas id="barChartYear" style="min-height: 250px; height: 250px; max-height: 250px; max-width: 100%;"></canvas>
                                </div>
                                <a id="yearPrev" class="carousel-control-prev" href="#" style="color:black; width:16px;"role="button" data-slide="prev">
                                    <i class="fas fa-chevron-circle-left"></i>
                                    <span class="sr-only">Previous</span>
                                </a>
                                <a id="yearNext" class="carousel-control-next" href="#" style="color:black; width:16px;" role="button" data-slide="next">
                                    <i class="fas fa-chevron-circle-right"></i>
                                    <span class="sr-only">Next</span>
                                </a>
                            </div>

                        </div>
                    </div>
                </div>
                <section class="card card-primary">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center flex-wrap mb-2">
                            <h2 class="h5 mb-0">Annual totals</h2>
                            <span id="annual-range" class="rq-sub"></span>
                        </div>
                        <div style="position:relative; height:280px">
                            <canvas id="barChartDecade" role="img" aria-label="Annual classifications for ten years"></canvas>
                        </div>
                        <p class="rq-sub mb-0 mt-2">Each bar sums the available months. A dash marks a year without records.</p>
                    </div>
                </section>
                <!-- /.row -->
            </div><!-- /.container-fluid -->
        </section>
        <!-- /.content -->
    </div>

    <?php require __DIR__.'/../transfer.php'; ?>
    <?php require __DIR__.'/../settings.php'; ?>
    <?php require __DIR__.'/../mcp.php'; ?>
    <?php require __DIR__.'/../logs.php'; ?>

    <!-- Main Footer -->
    <footer class="main-footer">
        <!-- To the right -->
        <div class="float-right d-none d-sm-inline">
            Version <?= Version::CURRENT ?>
        </div>
        <!-- Default to the left -->
        <strong>Copyright &copy; 2023 <a href="https://file-factory.de">File Factory</a>.</strong> All rights reserved.
    </footer>
</div>
<!-- ./wrapper -->

<!-- REQUIRED SCRIPTS -->

<!-- jQuery -->
<script src="adminlte/plugins/jquery/jquery.min.js"></script>
<!-- Bootstrap 4 -->
<script src="adminlte/plugins/bootstrap/js/bootstrap.bundle.min.js"></script>
<!-- ChartJS -->
<script src="external/chart.min.js" integrity="sha512-ElRFoEQdI5Ht6kZvyzXhYG9NqjtkmlkfYk0wr6wHxU9JEHakS7UJZNeml5ALk+8IKlU6jDgMabC3vkumRokgJA==" crossorigin="anonymous" referrerpolicy="no-referrer"></script>
<!-- AdminLTE App -->
<script src="adminlte/js/adminlte.min.js"></script>
<script src="dashboard.js?v=<?= hash_file('crc32b', __DIR__.'/dashboard.js') ?>"></script>
<script src="accounts.js?v=<?= hash_file('crc32b', __DIR__.'/accounts.js') ?>"></script>
<script src="reviews.js?v=<?= hash_file('crc32b', __DIR__.'/reviews.js') ?>"></script>
<script src="rules.js?v=<?= hash_file('crc32b', __DIR__.'/rules.js') ?>"></script>
<script src="activity.js?v=<?= hash_file('crc32b', __DIR__.'/activity.js') ?>"></script>
<script src="transfer.js?v=<?= hash_file('crc32b', __DIR__.'/transfer.js') ?>"></script>
<script src="settings.js?v=<?= hash_file('crc32b', __DIR__.'/settings.js') ?>"></script>
<script src="mcp.js?v=<?= hash_file('crc32b', __DIR__.'/mcp.js') ?>"></script>
</body>
</html>
