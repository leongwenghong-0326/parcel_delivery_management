<?php
// Start session if not already active
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Include required core files
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

// Protect page route for Riders only
require_role('rider');

$db = get_db_connection();
$user_id = $_SESSION['user_id'] ?? null;

$error_message = '';
$success_message = '';

// Helper function to generate UUID v4 if not defined in functions.php
if (!function_exists('generate_uuid')) {
    function generate_uuid()
    {
        return sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000,
            mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff)
        );
    }
}

// Helper function to sanitize output securely
if (!function_exists('sanitize')) {
    function sanitize($data)
    {
        return htmlspecialchars(trim($data ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

// -------------------------------------------------------------
// AJAX Endpoint: Update Rider Live GPS Location
// -------------------------------------------------------------
if (isset($_GET['action']) && $_GET['action'] === 'update_location') {
    header('Content-Type: application/json');
    $lat = filter_input(INPUT_POST, 'latitude', FILTER_VALIDATE_FLOAT);
    $lng = filter_input(INPUT_POST, 'longitude', FILTER_VALIDATE_FLOAT);
    $rider_id = $_POST['rider_id'] ?? '';

    if ($lat !== false && $lng !== false && !empty($rider_id)) {
        try {
            $stmtLoc = $db->prepare("
                INSERT INTO rider_locations (id, rider_id, latitude, longitude, recorded_at) 
                VALUES (:id, :rider_id, :lat, :lng, NOW())
            ");
            $stmtLoc->execute([
                ':id'       => generate_uuid(),
                ':rider_id' => $rider_id,
                ':lat'      => $lat,
                ':lng'      => $lng
            ]);
            echo json_encode(['status' => 'success']);
        } catch (Exception $e) {
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
    } else {
        echo json_encode(['status' => 'invalid', 'message' => 'Invalid coordinates']);
    }
    exit;
}

// -------------------------------------------------------------
// AJAX Endpoint: Fetch Rider Live Location & Active Assigned Parcel
// -------------------------------------------------------------
if (isset($_GET['action']) && $_GET['action'] === 'get_rider_locations') {
    header('Content-Type: application/json');
    $current_rider_id = $_GET['rider_id'] ?? '';
    try {
        $stmt = $db->prepare("
            SELECT 
                r.id AS rider_id, 
                u.name AS rider_name, 
                r.phone, 
                r.vehicle_number, 
                r.is_online,
                COALESCE(rl.latitude, 5.37780000) AS latitude, 
                COALESCE(rl.longitude, 100.39960000) AS longitude, 
                rl.recorded_at,
                p.id AS parcel_id,
                p.tracking_number,
                p.recipient_name,
                p.delivery_address,
                p.latitude AS dest_latitude,
                p.longitude AS dest_longitude,
                p.status AS parcel_status,
                (
                    SELECT COUNT(*) 
                    FROM parcels p_cnt 
                    WHERE p_cnt.assigned_rider_id = r.id 
                      AND p_cnt.status IN ('assigned', 'out_for_delivery') 
                      AND p_cnt.deleted_at IS NULL
                ) AS active_deliveries
            FROM riders r
            JOIN users u ON r.user_id = u.id
            LEFT JOIN (
                SELECT rider_id, MAX(recorded_at) AS max_time
                FROM rider_locations
                GROUP BY rider_id
            ) latest ON r.id = latest.rider_id
            LEFT JOIN rider_locations rl ON rl.rider_id = latest.rider_id AND rl.recorded_at = latest.max_time
            LEFT JOIN parcels p ON p.id = (
                SELECT id FROM parcels 
                WHERE assigned_rider_id = r.id 
                  AND status IN ('assigned', 'out_for_delivery') 
                  AND deleted_at IS NULL 
                ORDER BY created_at DESC 
                LIMIT 1
            )
            WHERE r.id = :rider_id 
              AND r.deleted_at IS NULL 
              AND u.deleted_at IS NULL
        ");
        $stmt->execute([':rider_id' => $current_rider_id]);
        $rider_data = $stmt->fetch(PDO::FETCH_ASSOC);

        echo json_encode(['status' => 'success', 'rider' => $rider_data]);
    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    }
    exit;
}

// -------------------------------------------------------------
// Verify Session User Exists in Database
// -------------------------------------------------------------
if ($user_id) {
    $stmtCheckUser = $db->prepare("SELECT id FROM users WHERE id = :user_id AND deleted_at IS NULL LIMIT 1");
    $stmtCheckUser->execute([':user_id' => $user_id]);
    if (!$stmtCheckUser->fetch()) {
        session_unset();
        session_destroy();
        header("Location: ../login.php?error=invalid_session");
        exit();
    }
}

// -------------------------------------------------------------
// Handle Form Submissions: Toggle Status & Parcel Updates
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 1. Toggle Online / Offline Status
    if (isset($_POST['action']) && $_POST['action'] === 'toggle_online_status') {
        $new_status = isset($_POST['is_online']) && $_POST['is_online'] == '1' ? 1 : 0;
        try {
            $stmtToggle = $db->prepare("
                UPDATE riders 
                SET is_online = :status, last_active_at = NOW() 
                WHERE user_id = :user_id AND deleted_at IS NULL
            ");
            $stmtToggle->execute([':status' => $new_status, ':user_id' => $user_id]);

            // Audit Log
            $stmtAudit = $db->prepare("
                INSERT INTO audit_logs (id, user_id, action, details, ip_address) 
                VALUES (:id, :user_id, 'STATUS_TOGGLE', :details, :ip)
            ");
            $stmtAudit->execute([
                ':id' => generate_uuid(),
                ':user_id' => $user_id,
                ':details' => 'Toggled duty status to ' . ($new_status ? 'ONLINE' : 'OFFLINE'),
                ':ip' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'
            ]);

            $success_message = "Status updated to " . ($new_status ? "ONLINE" : "OFFLINE");

            header("Location: dashboard.php");
            exit();
        } catch (Exception $e) {
            $error_message = "Failed to update status: " . $e->getMessage();
        }
    }

    // 2. Update Parcel Delivery Status (With Camera Capture & Proof Upload to `delivery_photos`)
    if (isset($_POST['action']) && $_POST['action'] === 'update_parcel_status') {
        $parcel_id  = $_POST['parcel_id'] ?? '';
        $new_status = $_POST['status'] ?? '';
        $allowed    = ['out_for_delivery', 'delivered', 'failed'];

        if (in_array($new_status, $allowed) && !empty($parcel_id)) {
            try {
                $proof_file_path = null;

                if ($new_status === 'delivered' && isset($_FILES['proof_image']) && $_FILES['proof_image']['error'] === UPLOAD_ERR_OK) {
                    $fileTmpPath   = $_FILES['proof_image']['tmp_name'];
                    $fileName      = $_FILES['proof_image']['name'];
                    $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

                    $allowedExtensions = ['jpg', 'jpeg', 'png', 'webp'];
                    if (in_array($fileExtension, $allowedExtensions)) {
                        $newFileName = 'proof_' . $parcel_id . '_' . time() . '.' . $fileExtension;
                        $uploadFileDir = __DIR__ . '/../uploads/delivery_proofs/';

                        if (!is_dir($uploadFileDir)) {
                            mkdir($uploadFileDir, 0755, true);
                        }

                        $dest_path = $uploadFileDir . $newFileName;
                        if (move_uploaded_file($fileTmpPath, $dest_path)) {
                            $proof_file_path = 'uploads/delivery_proofs/' . $newFileName;
                        } else {
                            throw new Exception("Error saving the captured delivery proof photo.");
                        }
                    } else {
                        throw new Exception("Invalid image format. Allowed formats: JPG, PNG, WEBP.");
                    }
                }

                // Update Parcel Status
                $stmtUpdate = $db->prepare("
                    UPDATE parcels 
                    SET status = :status 
                    WHERE id = :parcel_id AND deleted_at IS NULL
                ");
                $stmtUpdate->execute([':status' => $new_status, ':parcel_id' => $parcel_id]);

                if ($proof_file_path) {
                    $stmtPhoto = $db->prepare("
                        INSERT INTO delivery_photos (id, parcel_id, file_path, uploaded_at)
                        VALUES (:id, :parcel_id, :file_path, NOW())
                    ");
                    $stmtPhoto->execute([
                        ':id'        => generate_uuid(),
                        ':parcel_id' => $parcel_id,
                        ':file_path' => $proof_file_path
                    ]);
                }

                $stmtHistory = $db->prepare("
                    INSERT INTO parcel_status_history (id, parcel_id, status, changed_by_user_id, remarks, created_at)
                    VALUES (:id, :parcel_id, :status, :user_id, :remarks, NOW())
                ");
                $stmtHistory->execute([
                    ':id' => generate_uuid(),
                    ':parcel_id' => $parcel_id,
                    ':status' => $new_status,
                    ':user_id' => $user_id,
                    ':remarks' => $proof_file_path ? 'Delivered with camera photo proof stored' : 'Updated via Rider Dashboard'
                ]);

                $success_message = "Parcel status updated successfully!";
            } catch (Exception $e) {
                $error_message = "Failed to update parcel: " . $e->getMessage();
            }
        }
    }
}

// -------------------------------------------------------------
// Fetch Current Rider & User Details dynamically
// -------------------------------------------------------------
$rider = null;
try {
    $stmtRider = $db->prepare("
        SELECT 
            u.id AS user_id,
            u.name AS user_name,
            u.email AS user_email,
            u.profile_image AS user_profile_image,
            u.role AS user_role,
            r.id AS rider_id,
            r.phone AS vehicle_phone,
            r.vehicle_number,
            r.is_online,
            r.last_active_at
        FROM users u
        LEFT JOIN riders r ON r.user_id = u.id AND r.deleted_at IS NULL
        WHERE u.id = :user_id 
          AND u.deleted_at IS NULL
        LIMIT 1
    ");
    $stmtRider->execute([':user_id' => $user_id]);
    $rider = $stmtRider->fetch(PDO::FETCH_ASSOC);

    if ($rider && empty($rider['rider_id']) && $user_id) {
        $new_rider_id = generate_uuid();
        $stmtAutoCreate = $db->prepare("
            INSERT INTO riders (id, user_id, phone, vehicle_number, is_online, last_active_at)
            VALUES (:id, :user_id, 'N/A', 'N/A', 0, NOW())
        ");
        $stmtAutoCreate->execute([':id' => $new_rider_id, ':user_id' => $user_id]);

        $stmtRider->execute([':user_id' => $user_id]);
        $rider = $stmtRider->fetch(PDO::FETCH_ASSOC);
    }
} catch (Exception $e) {
    $error_message = "Database query error: " . $e->getMessage();
}

$rider_display_name = $rider['user_name'] ?? $_SESSION['name'] ?? $_SESSION['user_name'] ?? 'Rider';
$raw_db_image = trim($rider['user_profile_image'] ?? $_SESSION['profile_image'] ?? '');
$default_avatar = "https://ui-avatars.com/api/?name=" . urlencode($rider_display_name) . "&background=0284c7&color=ffffff&bold=true&rounded=true";
$profile_pic = $default_avatar;

if (!empty($raw_db_image)) {
    if (preg_match('/^(http|https|data:)/i', $raw_db_image)) {
        $profile_pic = $raw_db_image;
    } else {
        $clean_path = ltrim(preg_replace('#^(\.\./|\./)+#', '', $raw_db_image), '/\\');
        $filename   = basename($clean_path);

        $cand1_server = __DIR__ . '/../' . $clean_path;
        $cand1_web    = '../' . $clean_path;
        $cand2_server = __DIR__ . '/../uploads/profile_images/' . $filename;
        $cand2_web    = '../uploads/profile_images/' . $filename;
        $cand3_server = __DIR__ . '/../uploads/' . $filename;
        $cand3_web    = '../uploads/' . $filename;

        if (!empty($clean_path) && file_exists($cand1_server) && is_file($cand1_server)) {
            $profile_pic = $cand1_web;
        } elseif (file_exists($cand2_server) && is_file($cand2_server)) {
            $profile_pic = $cand2_web;
        } elseif (file_exists($cand3_server) && is_file($cand3_server)) {
            $profile_pic = $cand3_web;
        }
    }
}
$_SESSION['profile_image'] = $raw_db_image;

// -------------------------------------------------------------
// Fetch Active Assigned Parcels
// -------------------------------------------------------------
$assigned_parcels = [];
if ($rider && !empty($rider['rider_id'])) {
    try {
        $sqlParcels = "
            SELECT id, tracking_number, recipient_name, recipient_phone, 
                   delivery_address, status, created_at
            FROM parcels
            WHERE assigned_rider_id = :rider_id
              AND status IN ('pending', 'out_for_delivery')
              AND deleted_at IS NULL
            ORDER BY created_at DESC
        ";

        $stmtParcels = $db->prepare($sqlParcels);
        $stmtParcels->execute([':rider_id' => $rider['rider_id']]);
        $assigned_parcels = $stmtParcels->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $error_message = "Error fetching parcels: " . $e->getMessage();
    }
}

$page_title = "Rider Delivery Portal";
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= sanitize($page_title) ?></title>

    <!-- FontAwesome CSS -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" />

    <!-- Leaflet & Leaflet Routing Machine CSS -->
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <link rel="stylesheet" href="https://unpkg.com/leaflet-routing-machine@3.2.12/dist/leaflet-routing-machine.css" />

    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            background-color: #f1f5f9;
            color: #0f172a;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }

        .navbar {
            background-color: #0f172a;
            color: #ffffff;
            height: 60px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 20px;
        }

        .navbar-brand {
            font-size: 1.1rem;
            font-weight: 700;
            display: flex;
            align-items: center;
            gap: 10px;
            color: #ffffff;
            text-decoration: none;
        }

        .btn-logout {
            background-color: #ef4444;
            color: #ffffff;
            padding: 6px 14px;
            border-radius: 6px;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
            transition: background 0.2s;
        }

        .btn-logout:hover {
            background-color: #dc2626;
        }

        .user-profile-menu {
            display: flex;
            align-items: center;
            gap: 10px;
            color: #ffffff;
            text-decoration: none;
            font-size: 14px;
            font-weight: 500;
        }

        .nav-avatar {
            width: 36px;
            height: 36px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid #0284c7;
            background-color: #0284c7;
        }

        .container {
            max-width: 900px;
            margin: 24px auto;
            padding: 0 16px;
            width: 100%;
            flex: 1;
        }

        .card {
            background: #ffffff;
            border-radius: 12px;
            padding: 24px;
            border: 1px solid #e2e8f0;
            margin-bottom: 24px;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05);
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
            font-size: 1.25rem;
            font-weight: 700;
        }

        .alert {
            padding: 12px 16px;
            border-radius: 8px;
            font-size: 14px;
            margin-bottom: 16px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .alert-error {
            background-color: #fef2f2;
            color: #991b1b;
            border: 1px solid #fecaca;
        }

        .alert-success {
            background-color: #f0fdf4;
            color: #166534;
            border: 1px solid #bbf7d0;
        }

        .status-box {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background-color: #f8fafc;
            padding: 16px;
            border-radius: 8px;
            border: 1px solid #e2e8f0;
        }

        .status-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 12px;
            border-radius: 20px;
            font-weight: 700;
            font-size: 13px;
        }

        .status-online {
            background-color: #dcfce7;
            color: #15803d;
        }

        .status-offline {
            background-color: #f1f5f9;
            color: #64748b;
        }

        .btn-toggle {
            background-color: #0284c7;
            color: #ffffff;
            border: none;
            padding: 8px 16px;
            border-radius: 6px;
            font-weight: 600;
            cursor: pointer;
            font-size: 13px;
        }

        .btn-toggle:hover {
            background-color: #0369a1;
        }

        .parcel-item {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 16px;
            margin-bottom: 12px;
        }

        .parcel-item h3 {
            font-size: 1rem;
            color: #0284c7;
            margin-bottom: 8px;
            display: flex;
            justify-content: space-between;
        }

        .parcel-item p {
            font-size: 13px;
            color: #475569;
            margin-bottom: 4px;
        }

        .action-btns {
            margin-top: 12px;
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }

        .btn-action {
            border: none;
            padding: 8px 14px;
            border-radius: 6px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            text-decoration: none;
            color: #fff;
        }

        .btn-start {
            background-color: #3b82f6;
        }

        .btn-deliver {
            background-color: #22c55e;
        }

        .btn-fail {
            background-color: #ef4444;
        }

        /* Live Map Container */
        #map {
            height: 450px;
            width: 100%;
            border-radius: 8px;
            z-index: 10;
            border: 1px solid #cbd5e1;
        }

        .leaflet-routing-container {
            display: none !important;
        }

        /* Modal for Camera/Photo Proof */
        .modal {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.5);
            justify-content: center;
            align-items: center;
            z-index: 2000;
            padding: 16px;
        }

        .modal-content {
            background: #fff;
            padding: 20px;
            border-radius: 12px;
            max-width: 400px;
            width: 100%;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.15);
        }

        .modal-header {
            font-size: 1.1rem;
            font-weight: 700;
            margin-bottom: 12px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .close-modal {
            background: none;
            border: none;
            font-size: 1.2rem;
            cursor: pointer;
            color: #64748b;
        }
    </style>
</head>

<body>

    <nav class="navbar">
        <a href="dashboard.php" class="navbar-brand">
            <i class="fa-solid fa-motorcycle"></i>
            <span>Rider Delivery Portal</span>
        </a>
        <div style="display:flex; align-items:center; gap: 16px;">
            <a href="profile.php" class="user-profile-menu">
                <img src="<?= sanitize($profile_pic) ?>"
                    alt="<?= sanitize($rider_display_name) ?>"
                    class="nav-avatar"
                    data-fallback="<?= sanitize($default_avatar) ?>"
                    onerror="if(this.src !== this.dataset.fallback) { this.src = this.dataset.fallback; }">
                <span><?= sanitize($rider_display_name) ?></span>
            </a>
            <a href="../logout.php" class="btn-logout"><i class="fa-solid fa-right-from-bracket"></i> Logout</a>
        </div>
    </nav>

    <div class="container">
        <?php if (!empty($error_message)): ?>
            <div class="alert alert-error"><i class="fa-solid fa-triangle-exclamation"></i> <?= sanitize($error_message) ?></div>
        <?php endif; ?>

        <?php if (!empty($success_message)): ?>
            <div class="alert alert-success"><i class="fa-solid fa-circle-check"></i> <?= sanitize($success_message) ?></div>
        <?php endif; ?>

        <!-- Duty Status Card -->
        <div class="card">
            <div class="card-header">
                <h2 class="card-title"><i class="fa-solid fa-signal"></i> Duty Status</h2>
                <div>
                    <?php if (($rider['is_online'] ?? 0) == 1): ?>
                        <span class="status-badge status-online"><i class="fa-solid fa-circle"></i> Online & Radar Active</span>
                    <?php else: ?>
                        <span class="status-badge status-offline"><i class="fa-solid fa-circle"></i> Offline</span>
                    <?php endif; ?>
                </div>
            </div>

            <div class="status-box">
                <div>
                    <p style="font-size: 14px; font-weight: 600;">Vehicle Number: <?= sanitize($rider['vehicle_number'] ?? 'N/A') ?></p>
                    <p style="font-size: 13px; color: #64748b;">Toggle status to go active or pause delivery assignments.</p>
                </div>
                <form method="POST" action="dashboard.php">
                    <input type="hidden" name="action" value="toggle_online_status">
                    <input type="hidden" name="is_online" value="<?= ($rider['is_online'] ?? 0) == 1 ? '0' : '1' ?>">
                    <button type="submit" class="btn-toggle">
                        <?= ($rider['is_online'] ?? 0) == 1 ? 'Go Offline' : 'Go Online' ?>
                    </button>
                </form>
            </div>
        </div>

        <!-- Live Fleet Navigation Radar Map Card -->
        <div class="card">
            <div class="card-header">
                <h2 class="card-title"><i class="fa-solid fa-map-location-dot"></i> Live Navigation & Active Order Map</h2>
                <span class="status-badge status-online" id="radarStatusLabel">Live Radar Operational</span>
            </div>
            <p style="font-size: 13px; color: #64748b; margin-bottom: 12px;">Real-time map showing your current position and active delivery recipient address.</p>

            <!-- Active Route Distance & ETA Banner Added Above Map -->
            <div id="routeInfoBar" style="display: none; margin-bottom: 12px; background-color: #eff6ff; border: 1px solid #bfdbfe; padding: 12px 16px; border-radius: 8px; justify-content: space-between; align-items: center;">
                <div style="display: flex; align-items: center; gap: 8px; font-weight: 600; font-size: 14px; color: #1e3a8a;">
                    <i class="fa-solid fa-route" style="color: #2563eb;"></i>
                    <span>Active Route to Recipient</span>
                </div>
                <div id="routeEtaText" style="font-weight: 700; font-size: 14px; color: #1e3a8a;">
                    Calculating...
                </div>
            </div>

            <div id="map"></div>
        </div>

        <!-- Assigned Deliveries Card -->
        <div class="card">
            <div class="card-header">
                <h2 class="card-title"><i class="fa-solid fa-box-open"></i> Active Assigned Parcels (<?= count($assigned_parcels) ?>)</h2>
            </div>

            <?php if (empty($assigned_parcels)): ?>
                <p style="color: #64748b; font-size: 14px; text-align: center; padding: 20px 0;">No active deliveries assigned at the moment.</p>
            <?php else: ?>
                <?php foreach ($assigned_parcels as $parcel): ?>
                    <div class="parcel-item">
                        <h3>
                            <span><i class="fa-solid fa-barcode"></i> <?= sanitize($parcel['tracking_number']) ?></span>
                            <span style="font-size: 12px; padding: 4px 8px; border-radius: 4px; background: #e0f2fe; color: #0369a1;">
                                <?= sanitize(strtoupper(str_replace('_', ' ', $parcel['status']))) ?>
                            </span>
                        </h3>
                        <p><strong><i class="fa-solid fa-user"></i> Recipient:</strong> <?= sanitize($parcel['recipient_name']) ?> (<?= sanitize($parcel['recipient_phone'] ?? 'N/A') ?>)</p>
                        <p><strong><i class="fa-solid fa-location-dot"></i> Address:</strong> <?= sanitize($parcel['delivery_address']) ?></p>

                        <!-- Check if Rider is Online before showing Action Buttons -->
                        <?php if (($rider['is_online'] ?? 0) == 1): ?>
                            <div class="action-btns">
                                <?php if ($parcel['status'] === 'pending'): ?>
                                    <form method="POST" action="dashboard.php" style="display:inline;">
                                        <input type="hidden" name="action" value="update_parcel_status">
                                        <input type="hidden" name="parcel_id" value="<?= sanitize($parcel['id']) ?>">
                                        <input type="hidden" name="status" value="out_for_delivery">
                                        <button type="submit" class="btn-action btn-start"><i class="fa-solid fa-truck-fast"></i> Start Delivery</button>
                                    </form>
                                <?php endif; ?>

                                <?php if ($parcel['status'] === 'out_for_delivery'): ?>
                                    <button type="button" class="btn-action btn-deliver" onclick="openProofModal('<?= sanitize($parcel['id']) ?>')">
                                        <i class="fa-solid fa-camera"></i> Mark Delivered & Upload Proof
                                    </button>

                                    <form method="POST" action="dashboard.php" style="display:inline;">
                                        <input type="hidden" name="action" value="update_parcel_status">
                                        <input type="hidden" name="parcel_id" value="<?= sanitize($parcel['id']) ?>">
                                        <input type="hidden" name="status" value="failed">
                                        <button type="submit" class="btn-action btn-fail"><i class="fa-solid fa-circle-xmark"></i> Delivery Failed</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        <?php else: ?>
                            <p style="font-size: 13px; color: #ef4444; margin-top: 12px; font-weight: 500;">
                                <i class="fa-solid fa-circle-exclamation"></i> You are currently offline. Go online to enable delivery actions.
                            </p>
                        <?php endif; ?>

                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <!-- Proof Photo Capture & Upload Modal -->
        <div id="proofModal" class="modal">
            <div class="modal-content">
                <div class="modal-header">
                    <span><i class="fa-solid fa-camera-retro"></i> Upload Delivery Proof</span>
                    <button type="button" class="close-modal" onclick="closeProofModal()">&times;</button>
                </div>
                <form method="POST" action="dashboard.php" enctype="multipart/form-data">
                    <input type="hidden" name="action" value="update_parcel_status">
                    <input type="hidden" name="parcel_id" id="modalParcelId" value="">
                    <input type="hidden" name="status" value="delivered">

                    <p style="font-size: 13px; color: #475569; margin-bottom: 12px;">
                        Take a photo using your mobile camera or upload an image file from your device.
                    </p>

                    <div style="margin-bottom: 16px;">
                        <label style="display: block; font-size: 13px; font-weight: 600; margin-bottom: 6px;">Delivery Proof Photo:</label>
                        <input type="file" name="proof_image" accept="image/*" capture="environment" required style="width: 100%; font-size: 13px; padding: 6px; border: 1px solid #cbd5e1; border-radius: 6px;">
                    </div>

                    <div style="display: flex; justify-content: flex-end; gap: 8px;">
                        <button type="button" class="btn-action" style="background-color: #64748b;" onclick="closeProofModal()">Cancel</button>
                        <button type="submit" class="btn-action btn-deliver"><i class="fa-solid fa-upload"></i> Submit Proof</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Leaflet JS & Leaflet Routing Machine JS -->
        <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
        <script src="https://unpkg.com/leaflet-routing-machine@3.2.12/dist/leaflet-routing-machine.js"></script>

        <!-- Live GPS Tracking Script & Map Radar Integration -->
        <?php if ($rider && !empty($rider['rider_id'])): ?>
            <script>
                const riderId = "<?= sanitize($rider['rider_id']) ?>";
                const riderName = "<?= sanitize($rider_display_name) ?>";
                const vehicleNumber = "<?= sanitize($rider['vehicle_number'] ?? 'N/A') ?>";
                const vehiclePhone = "<?= sanitize($rider['vehicle_phone'] ?? 'N/A') ?>";
                // Keep this value in sync with the database. This allows GPS recording
                // to start without a dashboard refresh when an admin changes the rider to Online.
                let isOnline = <?= ($rider['is_online'] ?? 0) == 1 ? 'true' : 'false' ?>;
                let gpsIntervalId = null;

                // Synchronized with Admin map center coordinates (5.37780000, 100.39960000)
                const map = L.map('map').setView([5.37780000, 100.39960000], 13);

                L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    maxZoom: 19,
                    attribution: '&copy; OpenStreetMap contributors'
                }).addTo(map);

                let riderMarker = null;
                let recipientMarker = null;
                let routingControl = null;
                let mapHasCentered = false;
                let currentParcelId = null;

                const bikeIcon = L.divIcon({
                    html: '<div style="background:#0284c7; color:white; width:36px; height:36px; border-radius:50%; display:flex; align-items:center; justify-content:center; box-shadow:0 3px 8px rgba(0,0,0,0.4); border:2px solid #ffffff;"><i class="fa-solid fa-motorcycle" style="font-size:15px;"></i></div>',
                    className: 'custom-bike-marker',
                    iconSize: [36, 36],
                    iconAnchor: [18, 18]
                });

                const destinationIcon = L.divIcon({
                    html: '<div style="color:#ffffff; font-size:16px; display:flex; align-items:center; justify-content:center; background:#ef4444; width:30px; height:30px; border-radius:50%; border:2px solid #ffffff; box-shadow:0 2px 5px rgba(0,0,0,0.3);"><i class="fa-solid fa-location-dot"></i></div>',
                    className: 'custom-dest-marker',
                    iconSize: [30, 30],
                    iconAnchor: [15, 15]
                });

                function updateRiderMarkerPosition(lat, lng) {
                    if (!isOnline) return; // Do not show rider marker if offline

                    const popupContent = `<b>${riderName} (You)</b><br>Vehicle: ${vehicleNumber}<br>Phone: ${vehiclePhone}<br>Status: Online`;

                    if (riderMarker) {
                        riderMarker.setLatLng([lat, lng]);
                        riderMarker.getPopup().setContent(popupContent);
                    } else {
                        riderMarker = L.marker([lat, lng], {
                                icon: bikeIcon
                            }).addTo(map)
                            .bindPopup(popupContent);
                    }

                    if (!mapHasCentered) {
                        map.setView([lat, lng], 15);
                        mapHasCentered = true;
                    }
                }

                async function geocodeAddress(address) {
                    try {
                        let res = await fetch(`https://nominatim.openstreetmap.org/search?format=json&q=${encodeURIComponent(address)}`);
                        let data = await res.json();
                        if (data && data.length > 0) {
                            return [parseFloat(data[0].lat), parseFloat(data[0].lon)];
                        }

                        let simplifiedAddress = address.replace(/^[#\w\-\/]+,\s*/, '');
                        if (simplifiedAddress !== address) {
                            res = await fetch(`https://nominatim.openstreetmap.org/search?format=json&q=${encodeURIComponent(simplifiedAddress)}`);
                            data = await res.json();
                            if (data && data.length > 0) {
                                return [parseFloat(data[0].lat), parseFloat(data[0].lon)];
                            }
                        }
                    } catch (err) {
                        console.error("Geocoding error:", err);
                    }
                    return null;
                }

                function saveLocationToDB(lat, lng) {
                    if (!isOnline) return;

                    const formData = new FormData();
                    formData.append('rider_id', riderId);
                    formData.append('latitude', lat);
                    formData.append('longitude', lng);

                    fetch('dashboard.php?action=update_location', {
                        method: 'POST',
                        body: formData
                    }).then(() => {
                        fetchFleetLocations();
                    }).catch(err => console.error("GPS location ping failed:", err));
                }

                async function fetchFleetLocations() {
                    try {
                        const res = await fetch(`dashboard.php?action=get_rider_locations&rider_id=${riderId}`);
                        const data = await res.json();

                        if (data.status === 'success' && data.rider) {
                            const r = data.rider;

                            const isRiderOnline = parseInt(r.is_online) === 1;
                            const wasOnline = isOnline;
                            isOnline = isRiderOnline;

                            // Start saving real browser GPS data immediately when this rider
                            // becomes online. reports.php reads these same rider_locations rows.
                            if (!wasOnline && isOnline) {
                                sendGPSLocation();
                                if (!gpsIntervalId) {
                                    gpsIntervalId = setInterval(sendGPSLocation, 10000);
                                }
                            }

                            // If offline, completely clear rider marker, recipient marker, and route line
                            if (!isRiderOnline) {
                                if (riderMarker) {
                                    map.removeLayer(riderMarker);
                                    riderMarker = null;
                                }
                                if (recipientMarker) {
                                    map.removeLayer(recipientMarker);
                                    recipientMarker = null;
                                }
                                if (routingControl) {
                                    map.removeControl(routingControl);
                                    routingControl = null;
                                }
                                currentParcelId = null;

                                const routeBar = document.getElementById('routeInfoBar');
                                if (routeBar) routeBar.style.display = 'none';

                                return;
                            }

                            let riderLat = parseFloat(r.latitude);
                            let riderLng = parseFloat(r.longitude);

                            if (!isNaN(riderLat) && !isNaN(riderLng)) {
                                updateRiderMarkerPosition(riderLat, riderLng);
                            }

                            // Only show recipient marker and route line if status is strictly 'out_for_delivery' (Delivery Started)
                            if (r.parcel_id && r.parcel_status === 'out_for_delivery') {
                                let destLat = r.dest_latitude ? parseFloat(r.dest_latitude) : null;
                                let destLng = r.dest_longitude ? parseFloat(r.dest_longitude) : null;

                                if (!destLat || !destLng || destLat === 0) {
                                    const destCoords = await geocodeAddress(r.delivery_address);
                                    if (destCoords) {
                                        destLat = destCoords[0];
                                        destLng = destCoords[1];
                                    }
                                }

                                if (destLat && destLng) {
                                    const destPopup = `<b>Order: ${r.tracking_number}</b><br>Recipient: ${r.recipient_name}<br>Address: ${r.delivery_address}`;

                                    if (!recipientMarker) {
                                        recipientMarker = L.marker([destLat, destLng], {
                                                icon: destinationIcon
                                            }).addTo(map)
                                            .bindPopup(destPopup);
                                    } else {
                                        recipientMarker.setLatLng([destLat, destLng]);
                                        recipientMarker.getPopup().setContent(destPopup);
                                    }

                                    if (currentParcelId !== r.parcel_id || !routingControl) {
                                        currentParcelId = r.parcel_id;
                                        if (routingControl) {
                                            map.removeControl(routingControl);
                                        }

                                        routingControl = L.Routing.control({
                                            waypoints: [
                                                L.latLng(riderLat, riderLng),
                                                L.latLng(destLat, destLng)
                                            ],
                                            routeWhileDragging: false,
                                            addWaypoints: false,
                                            draggableWaypoints: false,
                                            fitSelectedRoutes: false,
                                            createMarker: function(i, wp) {
                                                if (i === 0) {
                                                    return L.marker(wp.latLng, {
                                                        icon: bikeIcon
                                                    }).bindPopup(`<b>${riderName} (You)</b>`);
                                                } else {
                                                    return L.marker(wp.latLng, {
                                                        icon: destinationIcon
                                                    }).bindPopup(destPopup);
                                                }
                                            },
                                            lineOptions: {
                                                styles: [{
                                                    color: '#0284c7',
                                                    opacity: 0.85,
                                                    weight: 6
                                                }]
                                            }
                                        }).addTo(map);

                                        routingControl.on('routesfound', function(e) {
                                            const summary = e.routes[0].summary;
                                            const distanceKm = (summary.totalDistance / 1000).toFixed(2);
                                            const timeMins = Math.round(summary.totalTime / 60);

                                            const routeBar = document.getElementById('routeInfoBar');
                                            const routeEtaText = document.getElementById('routeEtaText');
                                            if (routeBar && routeEtaText) {
                                                routeEtaText.textContent = `${distanceKm} km (${timeMins} mins away)`;
                                                routeBar.style.display = 'flex';
                                            }
                                        });
                                    } else if (routingControl) {
                                        routingControl.setWaypoints([
                                            L.latLng(riderLat, riderLng),
                                            L.latLng(destLat, destLng)
                                        ]);
                                    }
                                }
                            } else {
                                // If delivery has not started yet (e.g. status is pending/assigned or no active delivery), remove recipient marker and route line
                                currentParcelId = null;
                                if (routingControl) {
                                    map.removeControl(routingControl);
                                    routingControl = null;
                                }
                                if (recipientMarker) {
                                    map.removeLayer(recipientMarker);
                                    recipientMarker = null;
                                }
                                const routeBar = document.getElementById('routeInfoBar');
                                if (routeBar) routeBar.style.display = 'none';
                            }
                        }
                    } catch (err) {
                        console.error("Failed to fetch locations:", err);
                    }
                }

                function sendGPSLocation() {
                    if (!isOnline) return;

                    if ("geolocation" in navigator) {
                        navigator.geolocation.getCurrentPosition(position => {
                            const lat = position.coords.latitude;
                            const lng = position.coords.longitude;

                            updateRiderMarkerPosition(lat, lng);
                            saveLocationToDB(lat, lng);
                        }, err => {
                            console.warn("Geolocation error or permission denied:", err);
                        }, {
                            enableHighAccuracy: true,
                            timeout: 10000
                        });
                    }
                }

                // Only run initial geolocation if rider is online
                if (isOnline && "geolocation" in navigator) {
                    navigator.geolocation.getCurrentPosition(position => {
                        const lat = position.coords.latitude;
                        const lng = position.coords.longitude;
                        updateRiderMarkerPosition(lat, lng);
                    }, err => {
                        console.warn("Initial geolocation lookup failed:", err);
                    }, {
                        enableHighAccuracy: true,
                        timeout: 10000
                    });
                }

                if (isOnline) {
                    sendGPSLocation();
                }
                fetchFleetLocations();

                setInterval(fetchFleetLocations, 5000);
                if (isOnline) {
                    gpsIntervalId = setInterval(sendGPSLocation, 10000);
                }

                function openProofModal(parcelId) {
                    document.getElementById('modalParcelId').value = parcelId;
                    document.getElementById('proofModal').style.display = 'flex';
                }

                function closeProofModal() {
                    document.getElementById('proofModal').style.display = 'none';
                }
            </script>
        <?php endif; ?>
</body>

</html>
