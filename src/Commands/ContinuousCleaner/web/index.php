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
</head>
<body class="hold-transition sidebar-mini">
<div class="wrapper">

    <!-- Navbar -->
    <nav class="main-header navbar navbar-expand navbar-white navbar-light">
        <!-- Left navbar links -->
        <ul class="navbar-nav">
            <li class="nav-item">
                <a class="nav-link" data-widget="pushmenu" href="#" role="button"><i class="fas fa-bars"></i></a>
            </li>
            <li class="nav-item">
                <a href="#reviews" class="nav-link rq-link"><i class="fas fa-inbox mr-1"></i> Review queue <span class="badge badge-primary rq-count"></span></a>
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
                            <p>Review queue <span class="right badge badge-primary rq-count"></span></p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a id="rulesNav" href="#rules" class="nav-link" data-nav-item="rules">
                            <i class="nav-icon fas fa-sliders-h"></i>
                            <p>Rules</p>
                        </a>
                    </li>
                    <?php foreach ($status->accounts ?? [] as $account) : ?>
                    <li class="nav-item menu-open">
                        <a href="#" class="nav-link">
                            <i class="nav-icon fas fa-envelope"></i>
                            <p>
                                <?php echo htmlspecialchars($account->accountName); ?>
                                <i class="right fas fa-angle-left"></i>
                            </p>
                        </a>
                        <ul class="nav nav-treeview">
                            <li class="nav-item">
                                <a id="mailboxOverview" href="#" class="nav-link" data-nav-item="mailbox-overview">
                                    <i class="fas fa-chart-pie nav-icon"></i>
                                    <p>Overview</p>
                                </a>
                            </li>
                            <li class="nav-item">
                                <a id="mailboxMonthStats" href="#" class="nav-link" data-nav-item="mailbox-month">
                                    <i class="far fa-chart-bar nav-icon"></i>
                                    <p>Monthly Stats</p>
                                </a>
                            </li>
                            <li class="nav-item">
                                <a id="mailboxYearStats" href="#" class="nav-link" data-nav-item="mailbox-year">
                                    <i class="far fa-chart-bar nav-icon"></i>
                                    <p>Yearly Stats</p>
                                </a>
                            </li>
                        </ul>
                    </li>
                    <?php endforeach; ?>
                    <li class="nav-item">
                        <a href="#" class="nav-link" data-nav-item="logs">
                            <i class="nav-icon fas fa-file-medical-alt"></i>
                            <p>Logs</p>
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
        <!-- Content Header (Page header) -->
        <div class="content-header">
            <div class="container-fluid">
                <div class="row mb-2">
                    <div class="col-sm-6">
                        <h1 class="m-0">Dashboard</h1>
                        <p>This is the dasbhoard of Inbox Cleaner. It shows you all necessary information so you can rest assured that it's doing its thing to keep your inbox clean!
                            <i class="icon fa fa-broom"></i>
                        </p>
                    </div><!-- /.col -->
                    <div class="col-sm-6">
                        <ol class="float-sm-right">
                            <span class="right badge badge-btn">Inbox Cleaner v<?= Version::CURRENT ?></span>
                            <!--<li class="breadcrumb-item"><a href="#">Home</a></li>
                            <li class="breadcrumb-item active">Dashboard</li>-->
                        </ol>
                    </div> <!--/.col -->
                </div><!-- /.row -->
            </div><!-- /.container-fluid -->
        </div>
        <!-- /.content-header -->

        <!-- Main content -->
        <div class="content">
            <div class="container-fluid">

                <div class="status-cards">
                    <div class="info-box">
                        <span class="info-box-icon bg-blue elevation-1"><i class="fas fa-envelope"></i></span>
                        <div class="info-box-content">
                            <span class="info-box-text">Number of Accounts</span>
                            <span id="dashboardNumberOfAccounts" class="info-box-number skeleton-loader"></span>
                        </div>
                    </div>

                    <div id="dashboardStatus" class="info-box">
                        <span class="info-box-icon bg-success elevation-1"><i class="fas fa-heartbeat"></i></span>
                        <div class="info-box-content">
                            <span class="info-box-text">Inbox Cleaner Health</span>
                            <span class="info-box-number skeleton-loader"></span>
                            <small class="worker-state"></small>
                            <small class="last-scan"></small>
                        </div>
                    </div>

                    <div class="info-box">
                        <span class="info-box-icon bg-success elevation-1"><i class="fas fa-cog"></i></span>
                        <div class="info-box-content">
                            <span class="info-box-text">Runtime</span>
                            <span id="dashboardRuntime" class="info-box-number skeleton-loader"></span>
                        </div>
                    </div>

                    <div id="dashboardMemoryUsage" class="info-box">
                        <span class="info-box-icon bg-warning elevation-1"><i class="fas fa-memory"></i></span>
                        <div class="info-box-content">
                            <span class="info-box-text">Current Memory Usage</span>
                            <span class="info-box-number skeleton-loader"></span>
                        </div>
                    </div>
                </div>

                <h5 class="mb-2 mt-4">Configured Accounts</h5>
                <div class="row">
                    <div class="col-lg-3 col-6">

                        <div class="small-box bg-blue">
                            <div class="inner">
                                <h4><?= htmlspecialchars($status->accounts[0]->accountName ?? "") ?></h4>
                                <p><?= htmlspecialchars($status->accounts[0]->email ?? "") ?></p>
                            </div>
                            <div class="icon">
                                <i class="fas fa-envelope"></i>
                            </div>
                            <a href="#reviews" class="small-box-footer rq-link">
                                Review messages <i class="fas fa-arrow-circle-right"></i>
                            </a>
                        </div>
                    </div>
                </div>
            </div><!-- /.container-fluid -->
        </div>

        <!-- /.content -->
    </div>
    <!-- /.content-wrapper -->

    <?php require __DIR__.'/../reviews.php'; ?>
    <?php require __DIR__.'/../rules.php'; ?>
    <div class="content-wrapper mailbox-overview">
        <!-- Content Header (Page header) -->
        <section class="content-header">
            <div class="container-fluid">
                <div class="row mb-2">
                    <div class="col-sm-6">
                        <h1>Overview</h1>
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

    <div class="content-wrapper mailbox-month">
        <!-- Content Header (Page header) -->
        <section class="content-header">
            <div class="container-fluid">
                <div class="row mb-2">
                    <div class="col-sm-6">
                        <h1>Monthly Stats</h1>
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

    <div class="content-wrapper mailbox-year">
        <!-- Content Header (Page header) -->
        <section class="content-header">
            <div class="container-fluid">
                <div class="row mb-2">
                    <div class="col-sm-6">
                        <h1>Yearly Stats</h1>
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
                <!-- /.row -->
            </div><!-- /.container-fluid -->
        </section>
        <!-- /.content -->
    </div>

    <div class="content-wrapper logs" style="display:none;">
        <div class="content">
            <h2>TODO: Implement logs</h2>
        </div>
    </div>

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
</body>
</html>
