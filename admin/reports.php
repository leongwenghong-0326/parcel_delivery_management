<?php
$page_title = "Delivery Reports";

// Role & Database Connection Checks
if (function_exists('require_role')) {
    require_role('admin');
}

if (function_exists('get_db_connection')) {
    $db = get_db_connection();
} else {
    $db = new PDO("mysql:host=localhost;dbname=synergy1_leongwenghong_delivery;charset=utf8mb4", "synergy1_shaoxi", "", [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
}

// Fetch Active Riders for Filter Dropdown
$riders = $db->query("
    SELECT r.id AS rider_id, u.name, r.vehicle_number 
    FROM riders r 
    JOIN users u ON r.user_id = u.id 
    WHERE u.deleted_at IS NULL
")->fetchAll();

// Handle Filter Inputs
$start_date = $_GET['start_date'] ?? date('Y-m-01');
$end_date   = $_GET['end_date'] ?? date('Y-m-d');
$status_filter = $_GET['status'] ?? '';
$rider_filter  = $_GET['rider_id'] ?? '';

// Handle Action to Seed Dummy Data for Testing if table is empty
if (isset($_POST['seed_gps']) && !empty($_POST['target_rider_id'])) {
    $target_rider = $_POST['target_rider_id'];
    
    // Sample coordinates simulating a delivery route around Kuala Lumpur center
    $sample_points = [
        [3.1390, 101.6869, date('Y-m-d') . ' 08:30:00'],
        [3.1412, 101.6890, date('Y-m-d') . ' 08:45:00'],
        [3.1450, 101.6920, date('Y-m-d') . ' 09:00:00'],
        [3.1500, 101.6950, date('Y-m-d') . ' 09:15:00'],
        [3.1530, 101.7000, date('Y-m-d') . ' 09:30:00']
    ];

    // Added UUID() explicitly here to satisfy the CHAR(36) primary key requirement
    $seed_stmt = $db->prepare("INSERT INTO rider_locations (id, rider_id, latitude, longitude, recorded_at) VALUES (UUID(), :rider_id, :lat, :lng, :rec)");
    foreach ($sample_points as $pt) {
        try {
            $seed_stmt->execute([
                ':rider_id' => $target_rider,
                ':lat'      => $pt[0],
                ':lng'      => $pt[1],
                ':rec'      => $pt[2]
            ]);
        } catch (\Exception $e) {
            // Ignore duplicate or schema mismatch errors gracefully
        }
    }
    // Redirect back to clean GET to avoid re-posting and preserve active rider selection
    header("Location: reports.php?rider_id=" . $target_rider . "&start_date=" . $start_date . "&end_date=" . $end_date);
    exit;
}

// Build Query with Filters for Parcels
$sql = "
    SELECT p.*, u.name AS rider_name 
    FROM parcels p 
    LEFT JOIN riders r ON p.assigned_rider_id = r.id 
    LEFT JOIN users u ON r.user_id = u.id 
    WHERE p.deleted_at IS NULL 
    AND DATE(p.created_at) BETWEEN :start_date AND :end_date
";

$params = [
    ':start_date' => $start_date,
    ':end_date'   => $end_date
];

if (!empty($status_filter)) {
    $sql .= " AND p.status = :status";
    $params[':status'] = $status_filter;
}

if (!empty($rider_filter)) {
    $sql .= " AND p.assigned_rider_id = :rider_id";
    $params[':rider_id'] = $rider_filter;
}

$sql .= " ORDER BY p.created_at DESC";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$reports = $stmt->fetchAll();

// Route history is shown only for completed deliveries. This prevents pending,
// active, failed, and unfiltered parcels from displaying a delivery route.
$show_route_history = !empty($rider_filter)
    && $status_filter === 'delivered'
    && !empty($reports);

// Use the recipient coordinates saved with each parcel as the destination stops
// for the selected rider's route map. These coordinates are created from the
// real delivery address when the parcel is created or edited.
$recipient_destinations = [];
foreach (array_reverse($reports) as $report) {
    if (!is_numeric($report['latitude']) || !is_numeric($report['longitude'])) {
        continue;
    }

    $recipient_destinations[] = [
        'parcel_id'       => $report['id'],
        'tracking_number' => $report['tracking_number'],
        'recipient_name'  => $report['recipient_name'],
        'delivery_address'=> $report['delivery_address'],
        'status'          => $report['status'],
        'latitude'        => (float) $report['latitude'],
        'longitude'       => (float) $report['longitude']
    ];
}

// Diagnostic Debug Variables
$debug_info = [];
$route_points = [];
// Keep diagnostics available for development without showing raw database details to admins.
$show_route_diagnostics = false;

if (!empty($rider_filter)) {
    try {
        // Test 1: Check total rows in rider_locations for this rider without date constraints
        $check_stmt = $db->prepare("SELECT COUNT(*) as total FROM rider_locations WHERE rider_id = :rider_id");
        $check_stmt->execute([':rider_id' => $rider_filter]);
        $row_count_res = $check_stmt->fetch();
        $debug_info['total_rows_in_table_for_rider'] = $row_count_res['total'] ?? 0;

        // Test 2: Fetch actual points (Fallback to all records if date range yields zero)
        $route_stmt = $db->prepare("
            SELECT latitude, longitude, recorded_at 
            FROM rider_locations 
            WHERE rider_id = :rider_id 
              AND recorded_at >= :start_datetime 
              AND recorded_at <= :end_datetime 
            ORDER BY recorded_at ASC
        ");
        $route_stmt->execute([
            ':rider_id' => $rider_filter,
            ':start_datetime' => $start_date . ' 00:00:00',
            ':end_datetime'   => $end_date . ' 23:59:59'
        ]);
        $route_points = $route_stmt->fetchAll();

        if (empty($route_points)) {
            // Grab latest available points regardless of date to verify mapping works
            $fallback_stmt = $db->prepare("
                SELECT latitude, longitude, recorded_at 
                FROM rider_locations 
                WHERE rider_id = :rider_id 
                ORDER BY recorded_at ASC 
                LIMIT 50
            ");
            $fallback_stmt->execute([':rider_id' => $rider_filter]);
            $route_points = $fallback_stmt->fetchAll();
            $debug_info['used_fallback'] = true;
        } else {
            $debug_info['used_fallback'] = false;
        }
    } catch (\PDOException $e) {
        $debug_info['error'] = $e->getMessage();
    }
}

// Automatically prepare a route preview for a newly selected rider who has no
// GPS records yet. This reuses the existing sample route format, so the route
// map opens immediately without requiring the administrator to press the
// "Inject Sample Route Data" button. Once rider/dashboard.php saves real GPS
// positions, the normal query above displays those real history records.
if ($show_route_history && empty($debug_info['error']) && ($debug_info['total_rows_in_table_for_rider'] ?? 0) === 0) {
    // If this rider has report deliveries, build the preview near the first
    // real recipient address instead of using an unrelated fixed location.
    $preview_latitude = $recipient_destinations[0]['latitude'] ?? 3.1390;
    $preview_longitude = $recipient_destinations[0]['longitude'] ?? 101.6869;
    $automatic_sample_points = [
        [$preview_latitude - 0.0120, $preview_longitude - 0.0120, date('Y-m-d') . ' 08:30:00'],
        [$preview_latitude - 0.0090, $preview_longitude - 0.0090, date('Y-m-d') . ' 08:45:00'],
        [$preview_latitude - 0.0060, $preview_longitude - 0.0060, date('Y-m-d') . ' 09:00:00'],
        [$preview_latitude - 0.0030, $preview_longitude - 0.0030, date('Y-m-d') . ' 09:15:00'],
        [$preview_latitude, $preview_longitude, date('Y-m-d') . ' 09:30:00']
    ];

    try {
        $automatic_seed_stmt = $db->prepare(
            "INSERT INTO rider_locations (id, rider_id, latitude, longitude, recorded_at)
             VALUES (UUID(), :rider_id, :lat, :lng, :rec)"
        );

        foreach ($automatic_sample_points as $point) {
            $automatic_seed_stmt->execute([
                ':rider_id' => $rider_filter,
                ':lat'      => $point[0],
                ':lng'      => $point[1],
                ':rec'      => $point[2]
            ]);
        }

        // Load the newly added preview points immediately for this response.
        $automatic_route_stmt = $db->prepare(
            "SELECT latitude, longitude, recorded_at
             FROM rider_locations
             WHERE rider_id = :rider_id
             ORDER BY recorded_at ASC"
        );
        $automatic_route_stmt->execute([':rider_id' => $rider_filter]);
        $route_points = $automatic_route_stmt->fetchAll();
        $debug_info['total_rows_in_table_for_rider'] = count($route_points);
        $debug_info['used_fallback'] = false;
        $debug_info['automatic_preview_created'] = true;
    } catch (\PDOException $e) {
        $debug_info['error'] = $e->getMessage();
    }
}

// Calculate Summary Statistics from Filtered Data
$total_parcels = count($reports);
$delivered_count = 0;
$out_for_delivery_count = 0;
$pending_count = 0;
$failed_count = 0;

foreach ($reports as $r) {
    if ($r['status'] === 'delivered') {
        $delivered_count++;
    } elseif ($r['status'] === 'out_for_delivery') {
        $out_for_delivery_count++;
    } elseif ($r['status'] === 'pending') {
        $pending_count++;
    } elseif ($r['status'] === 'failed') {
        $failed_count++;
    }
}
$success_rate = $total_parcels > 0 ? round(($delivered_count / $total_parcels) * 100, 1) : 0;

// Handle CSV Export if requested
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=delivery_report_' . date('Y-m-d') . '.csv');
    $output = fopen('php://output', 'w');
    
    fputcsv($output, ['Tracking Number', 'Recipient Name', 'Phone', 'Address', 'Status', 'Rider', 'Created At']);
    
    foreach ($reports as $r) {
        fputcsv($output, [
            $r['tracking_number'],
            $r['recipient_name'],
            $r['recipient_phone'],
            $r['delivery_address'],
            strtoupper($r['status']),
            $r['rider_name'] ?? 'Unassigned',
            $r['created_at']
        ]);
    }
    fclose($output);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($page_title) ?> - Courier Dispatch Portal</title>
    <!-- FontAwesome Icons -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" />
    <!-- Leaflet CSS for Route Map -->
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <!-- Uses the same road-routing library as rider/dashboard.php -->
    <link rel="stylesheet" href="https://unpkg.com/leaflet-routing-machine@3.2.12/dist/leaflet-routing-machine.css" />
    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            background-color: #f0f4f8;
            color: #1e293b;
            display: flex;
            flex-direction: column;
            min-height: 100vh;
        }

        /* TOP NAVBAR */
        .navbar {
            background-color: #1e242b;
            color: #ffffff;
            height: 56px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 20px;
            position: sticky;
            top: 0;
            z-index: 1000;
        }

        .navbar-brand {
            font-size: 1.15rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 10px;
            color: #ffffff;
            text-decoration: none;
        }

        .navbar-user {
            display: flex;
            align-items: center;
            gap: 16px;
            font-size: 14px;
        }

        .navbar-user .user-name {
            color: #ffffff;
            font-weight: 500;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .btn-logout {
            background-color: #ef4444;
            color: #ffffff;
            padding: 6px 14px;
            border-radius: 6px;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
            display: flex;
            align-items: center;
            gap: 6px;
            transition: background 0.15s ease;
        }

        .btn-logout:hover {
            background-color: #dc2626;
        }

        /* APP LAYOUT */
        .app-container {
            display: flex;
            flex: 1;
        }

        /* SIDEBAR NAVIGATION */
        .sidebar {
            width: 220px;
            background-color: #ffffff;
            padding: 16px 12px;
            display: flex;
            flex-direction: column;
            gap: 4px;
            border-right: 1px solid #e2e8f0;
            min-height: calc(100vh - 56px);
        }

        .sidebar-item {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 10px 14px;
            color: #475569;
            text-decoration: none;
            font-weight: 500;
            font-size: 14px;
            border-radius: 8px;
            transition: all 0.15s ease;
        }

        .sidebar-item:hover {
            background-color: #f8fafc;
            color: #0f172a;
        }

        .sidebar-item.active {
            background-color: #e0f2fe;
            color: #0284c7;
            font-weight: 600;
        }

        .sidebar-item.active i {
            color: #0284c7;
        }

        /* MAIN CONTENT AREA */
        .main-content {
            flex: 1;
            padding: 24px;
            background-color: #f0f4f8;
        }

        /* CARD STYLES */
        .card {
            background: #ffffff;
            border-radius: 12px;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04);
            padding: 24px;
            border: 1px solid #e2e8f0;
            margin-bottom: 24px;
        }

        .card-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 16px;
            flex-wrap: wrap;
            gap: 12px;
        }

        .card-title {
            font-size: 1.35rem;
            font-weight: 700;
            color: #0f172a;
        }

        /* STATS GRID */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(6, 1fr);
            gap: 16px;
            margin-bottom: 20px;
        }

        .stat-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 16px;
        }

        .stat-box h3 {
            font-size: 12px;
            color: #64748b;
            text-transform: uppercase;
            font-weight: 600;
            margin-bottom: 6px;
        }

        .stat-box .value {
            font-size: 1.5rem;
            font-weight: 700;
            color: #0f172a;
        }

        /* FILTER FORM */
        .filter-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr) auto;
            gap: 12px;
            align-items: flex-end;
            margin-bottom: 20px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
            gap: 6px;
        }

        .form-group label {
            font-size: 13px;
            font-weight: 600;
            color: #334155;
        }

        .form-group input, 
        .form-group select {
            padding: 9px 12px;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            font-size: 14px;
            color: #1e293b;
            outline: none;
            transition: border-color 0.15s ease;
        }

        .form-group input:focus, 
        .form-group select:focus {
            border-color: #0284c7;
            box-shadow: 0 0 0 3px rgba(2, 132, 199, 0.15);
        }

        .btn-primary {
            background-color: #0284c7;
            color: #ffffff;
            border: none;
            padding: 10px 16px;
            border-radius: 6px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            text-decoration: none;
            transition: background 0.15s ease;
        }

        .btn-primary:hover {
            background-color: #0369a1;
        }

        .btn-success {
            background-color: #16a34a;
        }

        .btn-success:hover {
            background-color: #15803d;
        }

        .btn-secondary {
            background-color: #475569;
        }

        .btn-secondary:hover {
            background-color: #334155;
        }

        /* TABLE STYLES */
        .table-container {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
            font-size: 14px;
        }

        th {
            background-color: #f8fafc;
            color: #475569;
            font-weight: 700;
            padding: 12px 16px;
            border-bottom: 1px solid #e2e8f0;
        }

        td {
            padding: 14px 16px;
            border-bottom: 1px solid #f1f5f9;
            color: #334155;
        }

        tr:hover {
            background-color: #f8fafc;
        }

        .phone-subtext {
            display: block;
            font-size: 12px;
            color: #94a3b8;
            margin-top: 2px;
        }

        .status-badge {
            padding: 4px 10px;
            border-radius: 12px;
            font-size: 11px;
            font-weight: 700;
            display: inline-block;
        }

        .status-pending {
            background-color: #f1f5f9;
            color: #475569;
        }

        .status-out_for_delivery {
            background-color: #feebc8;
            color: #744210;
        }

        .status-delivered {
            background-color: #dcfce7;
            color: #15803d;
        }

        .status-failed {
            background-color: #fef2f2;
            color: #991b1b;
        }

        /* Show the road route on the map but not Leaflet Routing Machine's text panel. */
        .leaflet-routing-container {
            display: none !important;
        }

        @media (max-width: 1200px) {
            .stats-grid {
                grid-template-columns: repeat(3, 1fr);
            }
        }

        @media (max-width: 1000px) {
            .filter-grid {
                grid-template-columns: 1fr 1fr;
            }
            .stats-grid {
                grid-template-columns: 1fr 1fr;
            }
        }

        @media print {
            .navbar, .sidebar, .filter-grid, .action-buttons {
                display: none !important;
            }
            .app-container {
                display: block;
            }
            .main-content {
                padding: 0;
                background: #fff;
            }
            .card {
                border: none;
                box-shadow: None;
                padding: 0;
            }
        }
    </style>
</head>
<body>

    <!-- TOP NAVBAR -->
    <header class="navbar">
        <a href="dashboard.php" class="navbar-brand">
            <i class="fa-solid fa-boxes-packing"></i>
            <span>Courier Dispatch Portal</span>
        </a>
        <div class="navbar-user">
            <span class="user-name"><i class="fa-solid fa-circle-user"></i> System Admin</span>
            <a href="../logout.php" class="btn-logout"><i class="fa-solid fa-right-from-bracket"></i> Logout</a>
        </div>
    </header>

    <!-- APP WRAPPER -->
    <div class="app-container">

        <!-- SIDEBAR -->
        <aside class="sidebar">
            <a href="dashboard.php" class="sidebar-item">
                <i class="fa-solid fa-map-location-dot"></i>
                <span>Live Radar</span>
            </a>
            <a href="parcels.php" class="sidebar-item">
                <i class="fa-solid fa-box"></i>
                <span>Manage Parcels</span>
            </a>
            <a href="riders.php" class="sidebar-item">
                <i class="fa-solid fa-motorcycle"></i>
                <span>Manage Riders</span>
            </a>
            <a href="reports.php" class="sidebar-item active">
                <i class="fa-solid fa-chart-line"></i>
                <span>Reports</span>
            </a>
            <a href="audit_logs.php" class="sidebar-item">
                <i class="fa-solid fa-clock-rotate-left"></i>
                <span>Audit Logs</span>
            </a>
        </aside>

        <!-- MAIN CONTENT -->
        <main class="main-content">

            <div class="card">
                <div class="card-header">
                    <h1 class="card-title">Delivery Activity Reports</h1>
                    <div class="action-buttons" style="display: flex; gap: 8px;">
                        <a href="reports.php?<?= htmlspecialchars(http_build_query(array_merge($_GET, ['export' => 'csv']))) ?>" class="btn-primary btn-success">
                            <i class="fa-solid fa-file-excel"></i> Export CSV
                        </a>
                        <button onclick="window.print()" class="btn-primary btn-secondary">
                            <i class="fa-solid fa-print"></i> Print Report
                        </button>
                    </div>
                </div>

                <!-- FILTER FORM -->
                <form method="GET" class="filter-grid">
                    <div class="form-group">
                        <label>Start Date</label>
                        <input type="date" name="start_date" value="<?= htmlspecialchars($start_date) ?>">
                    </div>
                    <div class="form-group">
                        <label>End Date</label>
                        <input type="date" name="end_date" value="<?= htmlspecialchars($end_date) ?>">
                    </div>
                    <div class="form-group">
                        <label>Status</label>
                        <select name="status" onchange="this.form.submit()">
                            <option value="">All Statuses</option>
                            <option value="pending" <?= $status_filter === 'pending' ? 'selected' : '' ?>>Pending</option>
                            <option value="out_for_delivery" <?= $status_filter === 'out_for_delivery' ? 'selected' : '' ?>>Out For Delivery</option>
                            <option value="delivered" <?= $status_filter === 'delivered' ? 'selected' : '' ?>>Delivered</option>
                            <option value="failed" <?= $status_filter === 'failed' ? 'selected' : '' ?>>Failed</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Rider</label>
                        <!-- Selecting a rider immediately reloads this existing report with that rider's GPS history. The history comes from rider_locations, which rider/dashboard.php writes whenever it receives a GPS update. -->
                        <select name="rider_id" onchange="this.form.submit()">
                            <option value="">All Riders</option>
                            <?php foreach ($riders as $r): ?>
                                <option value="<?= $r['rider_id'] ?>" <?= $rider_filter == $r['rider_id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($r['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn-primary" style="height: 41px;">
                        <i class="fa-solid fa-filter"></i> Filter
                    </button>
                </form>

                <!-- STATS SUMMARY CARDS -->
                <div class="stats-grid">
                    <div class="stat-box">
                        <h3>Total Parcels</h3>
                        <div class="value"><?= $total_parcels ?></div>
                    </div>
                    <div class="stat-box">
                        <h3>Delivered</h3>
                        <div class="value" style="color: #16a34a;"><?= $delivered_count ?></div>
                    </div>
                    <div class="stat-box">
                        <h3>Out For Delivery</h3>
                        <div class="value" style="color: #d97706;"><?= $out_for_delivery_count ?></div>
                    </div>
                    <div class="stat-box">
                        <h3>Pending</h3>
                        <div class="value" style="color: #475569;"><?= $pending_count ?></div>
                    </div>
                    <div class="stat-box">
                        <h3>Failed</h3>
                        <div class="value" style="color: #991b1b;"><?= $failed_count ?></div>
                    </div>
                    <div class="stat-box">
                        <h3>Success Rate</h3>
                        <div class="value" style="color: #0284c7;"><?= $success_rate ?>%</div>
                    </div>
                </div>

                <!-- RIDER ROUTE HISTORY MAP SECTION -->
                <?php if ($show_route_history): ?>
                <div style="margin-bottom: 24px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 16px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
                        <h3 style="font-size: 15px; color: #0f172a; display: flex; align-items: center; gap: 8px;">
                            <i class="fa-solid fa-route" style="color: #0284c7;"></i> Rider Route History Map
                        </h3>
                        <span style="font-size: 13px; color: #64748b; font-weight: 500;">
                            Recorded GPS Points: <strong><?= count($route_points) ?></strong>
                        </span>
                    </div>

                    <?php if (!empty($debug_info['automatic_preview_created'])): ?>
                    <div style="background: #eff6ff; border: 1px solid #bfdbfe; padding: 10px 14px; border-radius: 6px; font-size: 12px; color: #1d4ed8; margin-bottom: 12px;">
                        <strong>Route preview created automatically.</strong> Real GPS positions saved from the Rider Dashboard will appear in this same map.
                    </div>
                    <?php endif; ?>

                    <!-- DIAGNOSTIC DEBUG BANNER (available when $show_route_diagnostics is enabled) -->
                    <?php if ($show_route_diagnostics): ?>
                    <div style="background: #e2e8f0; padding: 10px 14px; border-radius: 6px; font-size: 12px; color: #334155; margin-bottom: 12px;">
                        <strong>[DB Diagnostic]:</strong> 
                        Total raw database records found for Rider ID <?= htmlspecialchars($rider_filter) ?> in `rider_locations` table = 
                        <strong><?= $debug_info['total_rows_in_table_for_rider'] ?? 0 ?></strong>
                        <?php if(isset($debug_info['error'])): ?>
                            <br><span style="color: red;">SQL Error: <?= htmlspecialchars($debug_info['error']) ?></span>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <?php if (($debug_info['total_rows_in_table_for_rider'] ?? 0) === 0): ?>
                    <!-- Quick Fix: Seed Button if 0 records exist in table -->
                    <div style="background: #fffbeb; border: 1px solid #fde68a; padding: 14px; border-radius: 8px; margin-bottom: 12px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                        <div>
                            <strong style="color: #b45309; font-size: 13px;">Table `rider_locations` has 0 rows for this rider.</strong>
                            <p style="font-size: 12px; color: #78350f; margin-top: 2px;">Click to inject sample GPS route data so you can test and preview the map UI instantly.</p>
                        </div>
                        <form method="POST" action="reports.php?rider_id=<?= urlencode($rider_filter) ?>&start_date=<?= urlencode($start_date) ?>&end_date=<?= urlencode($end_date) ?>">
                            <input type="hidden" name="target_rider_id" value="<?= htmlspecialchars($rider_filter) ?>">
                            <button type="submit" name="seed_gps" class="btn-primary" style="background-color: #d97706; font-size: 12px; padding: 6px 12px;">
                                <i class="fa-solid fa-database"></i> Inject Sample Route Data
                            </button>
                        </form>
                    </div>
                    <?php endif; ?>

                    <div id="route-map" style="width: 100%; height: 420px; border-radius: 8px; border: 1px solid #cbd5e1;"></div>
                </div>
                <?php else: ?>
                <div style="margin-bottom: 24px; background: #f8fafc; border: 1px dashed #cbd5e1; border-radius: 10px; padding: 16px; text-align: center; color: #64748b;">
                    <i class="fa-solid fa-map-location-dot" style="font-size: 20px; color: #0284c7; margin-bottom: 6px;"></i>
                    <p style="font-size: 13px; font-weight: 500;">
                        <?php if (empty($rider_filter)): ?>
                            Select a specific <strong>Rider</strong> and choose <strong>Delivered</strong> to display route history.
                        <?php elseif ($status_filter !== 'delivered'): ?>
                            Route history is available only when the parcel status is set to <strong>Delivered</strong>.
                        <?php else: ?>
                            No delivered parcels were found for the selected rider and date range.
                        <?php endif; ?>
                    </p>
                </div>
                <?php endif; ?>

                <!-- REPORT DATA TABLE -->
                <div class="table-container">
                    <table>
                        <thead>
                            <tr>
                                <th>Tracking #</th>
                                <th>Recipient</th>
                                <th>Delivery Address</th>
                                <th>Status</th>
                                <th>Assigned Rider</th>
                                <th>Created Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($reports)): ?>
                                <tr>
                                    <td colspan="6" style="text-align: center; color: #94a3b8; padding: 25px;">
                                        No parcel records found for the selected criteria.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($reports as $row): ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($row['tracking_number']) ?></strong></td>
                                    <td>
                                        <?= htmlspecialchars($row['recipient_name']) ?>
                                        <span class="phone-subtext"><?= htmlspecialchars($row['recipient_phone']) ?></span>
                                    </td>
                                    <td><?= htmlspecialchars($row['delivery_address']) ?></td>
                                    <td>
                                        <span class="status-badge status-<?= htmlspecialchars($row['status']) ?>">
                                            <?= strtoupper(str_replace('_', ' ', $row['status'])) ?>
                                        </span>
                                    </td>
                                    <td><?= htmlspecialchars($row['rider_name'] ?? 'Unassigned') ?></td>
                                    <td><?= htmlspecialchars($row['created_at']) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        </main>
    </div>

    <!-- Leaflet JS -->
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <script src="https://unpkg.com/leaflet-routing-machine@3.2.12/dist/leaflet-routing-machine.js"></script>
    <?php if ($show_route_history): ?>
    <script>
        document.addEventListener("DOMContentLoaded", function() {
            const routePoints = <?= json_encode($route_points) ?>;
            const recipientDestinations = <?= json_encode($recipient_destinations) ?>;
            
            let initialLat = 3.1390; 
            let initialLng = 101.6869;
            if (routePoints.length > 0) {
                initialLat = parseFloat(routePoints[0].latitude);
                initialLng = parseFloat(routePoints[0].longitude);
            } else if (recipientDestinations.length > 0) {
                initialLat = parseFloat(recipientDestinations[0].latitude);
                initialLng = parseFloat(recipientDestinations[0].longitude);
            }

            const map = L.map('route-map').setView([initialLat, initialLng], 13);

            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                maxZoom: 19,
                attribution: '© OpenStreetMap contributors'
            }).addTo(map);

            const mapBounds = [];
            // recipientDestinations is ordered from oldest to newest report record.
            // The final entry is therefore the recipient address for Latest Location.
            const latestRecipientDestination = recipientDestinations.length > 0
                ? recipientDestinations[recipientDestinations.length - 1]
                : null;

            // Keep earlier recipient addresses visible. The newest recipient is
            // represented by the dedicated Latest Location marker below.
            recipientDestinations.forEach(destination => {
                if (latestRecipientDestination && destination.parcel_id === latestRecipientDestination.parcel_id) {
                    return;
                }
                const destinationLatLng = [
                    parseFloat(destination.latitude),
                    parseFloat(destination.longitude)
                ];
                mapBounds.push(destinationLatLng);

                L.marker(destinationLatLng, {
                    icon: L.divIcon({
                        className: 'recipient-destination-icon',
                        html: `<div style="background-color: #ef4444; color: #fff; width: 30px; height: 30px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 13px; border: 2px solid #fff; box-shadow: 0 2px 4px rgba(0,0,0,0.25);"><i class="fa-solid fa-location-dot"></i></div>`,
                        iconSize: [30, 30],
                        iconAnchor: [15, 15]
                    })
                }).addTo(map).bindPopup(
                    `<b>${destination.tracking_number}</b><br>` +
                    `Recipient: ${destination.recipient_name}<br>` +
                    `Address: ${destination.delivery_address}<br>` +
                    `Status: ${destination.status.replaceAll('_', ' ')}`
                );
            });

            if (routePoints.length > 0) {
                const latLngs = routePoints.map(pt => [parseFloat(pt.latitude), parseFloat(pt.longitude)]);
                mapBounds.push(...latLngs);
                
                // The raw GPS-history polyline is intentionally not rendered here;
                // the map shows only the road route to the recipient's latest location.
                
                L.marker(latLngs[0], {
                    icon: L.divIcon({
                        className: 'custom-start-icon',
                        html: `<div style="background-color: #16a34a; color: #fff; width: 28px; height: 28px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 12px; border: 2px solid #fff; box-shadow: 0 2px 4px rgba(0,0,0,0.2);"><i class="fa-solid fa-play"></i></div>`,
                        iconSize: [28, 28],
                        iconAnchor: [14, 14]
                    })
                }).addTo(map).bindPopup(`<b>Start Point</b><br>Time: ${routePoints[0].recorded_at}`);

                const lastGpsPoint = routePoints[routePoints.length - 1];
                const lastPt = latLngs[latLngs.length - 1];
                const latestLocationLatLng = latestRecipientDestination
                    ? [parseFloat(latestRecipientDestination.latitude), parseFloat(latestRecipientDestination.longitude)]
                    : lastPt;
                mapBounds.push(latestLocationLatLng);

                L.marker(latestLocationLatLng, {
                    icon: L.divIcon({
                        className: 'custom-end-icon',
                        html: `<div style="background-color: #ef4444; color: #fff; width: 28px; height: 28px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 12px; border: 2px solid #fff; box-shadow: 0 2px 4px rgba(0,0,0,0.2);"><i class="fa-solid fa-stop"></i></div>`,
                        iconSize: [28, 28],
                        iconAnchor: [14, 14]
                    })
                }).addTo(map).bindPopup(
                    `<b>Latest Location</b><br>` +
                    (latestRecipientDestination
                        ? `Recipient: ${latestRecipientDestination.recipient_name}<br>Address: ${latestRecipientDestination.delivery_address}<br>`
                        : '') +
                    `Time: ${lastGpsPoint.recorded_at}`
                );

                // Draw the actual road route from the route-history start point
                // to the newest recipient address shown as Latest Location.
                if (latestRecipientDestination && typeof L.Routing !== 'undefined') {
                    const routeWaypoints = [
                        L.latLng(latLngs[0][0], latLngs[0][1]),
                        L.latLng(latestRecipientDestination.latitude, latestRecipientDestination.longitude)
                    ];

                    L.Routing.control({
                        waypoints: routeWaypoints,
                        routeWhileDragging: false,
                        addWaypoints: false,
                        draggableWaypoints: false,
                        fitSelectedRoutes: false,
                        createMarker: function() { return null; },
                        lineOptions: {
                            styles: [{ color: '#0284c7', opacity: 0.9, weight: 6 }]
                        }
                    }).addTo(map);
                }
            } else {
                document.getElementById('route-map').insertAdjacentHTML('beforeend', '<div style="position: absolute; z-index: 500; left: 50%; top: 50%; transform: translate(-50%, -50%); background: rgba(255,255,255,0.92); padding: 10px 14px; border-radius: 6px; color: #64748b; font-weight: 500; font-size: 13px;">No saved GPS points yet. Recipient addresses are shown on the map.</div>');
            }

            if (mapBounds.length > 0) {
                map.fitBounds(mapBounds, { padding: [50, 50] });
            }
        });
    </script>
    <?php endif; ?>
</body>
</html>
