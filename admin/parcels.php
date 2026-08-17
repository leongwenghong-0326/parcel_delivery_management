<?php
$page_title = "Parcel Management";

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

$ors_api_key = 'eyJvcmciOiI1YjNjZTM1OTc4NTExMTAwMDFjZjYyNDgiLCJpZCI6ImE3YWQxMDdlOTA1YjQwM2JiYjAzNmJjZjg0MTQ5NWNhIiwiaCI6Im11cm11cjY0In0=';
$message = '';
$error = '';

// Helper function to normalize proof image paths for the admin view
function getProofImageUrl($path) {
    if (empty($path)) return '';
    if (strpos($path, '../') === 0) {
        return substr($path, 3);
    }
    return $path;
}

// Helper function for geocoding using cURL
function geocodeAddress($address, $api_key) {
    $lat = null;
    $lng = null;

    // Strip out Chinese characters for API queries as external geocoders (OSM/Nominatim/ORS) don't support them well
    $clean_address = preg_replace('/[\x{4e00}-\x{9fa5}]/u', '', $address);
    $clean_address = trim(preg_replace('/,\s*,/', ',', $clean_address), ', ');
    $query_address = !empty($clean_address) ? $clean_address : $address;

    $makeCurlRequest = function($url, $headers = []) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        if (!empty($headers)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $response = curl_exec($ch);
        curl_close($ch);
        return $response;
    };

    // Try OpenRouteService Geocoding API via cURL
    $geo_url = "https://api.openrouteservice.org/geocode/search?api_key={$api_key}&text=" . urlencode($query_address);
    $geo_response = $makeCurlRequest($geo_url, ["User-Agent: ParcelApp/1.0"]);
    if ($geo_response) {
        $geo_data = json_decode($geo_response, true);
        if (!empty($geo_data['features'][0]['geometry']['coordinates'])) {
            $lng = $geo_data['features'][0]['geometry']['coordinates'][0];
            $lat = $geo_data['features'][0]['geometry']['coordinates'][1];
        }
    }

    // Fallback OpenStreetMap Geocoding via cURL (with accept-language=en to prevent Chinese results)
    if (!$lat || !$lng) {
        $nom_url = "https://nominatim.openstreetmap.org/search?format=json&accept-language=en&countrycodes=my&q=" . urlencode($query_address);
        $nom_response = $makeCurlRequest($nom_url, ["User-Agent: ParcelApp/1.0"]);
        if ($nom_response) {
            $nom_data = json_decode($nom_response, true);
            if (!empty($nom_data[0]['lat'])) {
                $lat = $nom_data[0]['lat'];
                $lng = $nom_data[0]['lon'];
            }
        }
    }

    return [$lat, $lng];
}

// Handle Parcel Creation Form Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create_parcel') {
    $recipient_name   = trim($_POST['recipient_name'] ?? '');
    $recipient_phone  = trim($_POST['recipient_phone'] ?? '');
    $delivery_address = trim($_POST['delivery_address'] ?? '');
    $assigned_rider_id = $_POST['assigned_rider_id'] ?? null;

    if (!empty($recipient_name) && !empty($recipient_phone) && !empty($delivery_address)) {
        $tracking_number = 'TRK-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        
        list($lat, $lng) = geocodeAddress($delivery_address, $ors_api_key);

        // Updated default status to 'pending' upon new order creation
        $status = 'pending';

        $stmt = $db->prepare("
            INSERT INTO parcels 
            (id, tracking_number, recipient_name, recipient_phone, delivery_address, latitude, longitude, status, assigned_rider_id) 
            VALUES (UUID(), :tracking, :name, :phone, :address, :lat, :lng, :status, :rider_id)
        ");
        
        $stmt->execute([
            ':tracking' => $tracking_number,
            ':name'     => $recipient_name,
            ':phone'    => $recipient_phone,
            ':address'  => $delivery_address,
            ':lat'      => $lat,
            ':lng'      => $lng,
            ':status'   => $status,
            ':rider_id' => !empty($assigned_rider_id) ? $assigned_rider_id : null
        ]);

        $message = "Parcel {$tracking_number} created with Pending status! Address converted to map coordinates.";
    } else {
        $error = "Please fill in all required fields.";
    }
}

// Handle Parcel Update Form Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_parcel') {
    $parcel_id        = $_POST['parcel_id'] ?? '';
    $recipient_name   = trim($_POST['recipient_name'] ?? '');
    $recipient_phone  = trim($_POST['recipient_phone'] ?? '');
    $delivery_address = trim($_POST['delivery_address'] ?? '');
    $assigned_rider_id = $_POST['assigned_rider_id'] ?? null;
    $status           = $_POST['status'] ?? 'pending';

    if (!empty($parcel_id) && !empty($recipient_name) && !empty($recipient_phone) && !empty($delivery_address)) {
        list($lat, $lng) = geocodeAddress($delivery_address, $ors_api_key);

        $stmt = $db->prepare("
            UPDATE parcels 
            SET recipient_name = :name,
                recipient_phone = :phone,
                delivery_address = :address,
                latitude = :lat,
                longitude = :lng,
                status = :status,
                assigned_rider_id = :rider_id,
                updated_at = NOW()
            WHERE id = :id AND deleted_at IS NULL
        ");

        $stmt->execute([
            ':name'     => $recipient_name,
            ':phone'    => $recipient_phone,
            ':address'  => $delivery_address,
            ':lat'      => $lat,
            ':lng'      => $lng,
            ':status'   => $status,
            ':rider_id' => !empty($assigned_rider_id) ? $assigned_rider_id : null,
            ':id'       => $parcel_id
        ]);

        $message = "Parcel updated successfully!";
    } else {
        $error = "Failed to update parcel. Please ensure all required fields are filled.";
    }
}

// Handle Parcel Soft Delete Action
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_parcel') {
    $parcel_id = $_POST['parcel_id'] ?? '';

    if (!empty($parcel_id)) {
        $stmt = $db->prepare("UPDATE parcels SET deleted_at = NOW() WHERE id = :id");
        $stmt->execute([':id' => $parcel_id]);
        $message = "Parcel deleted successfully!";
    } else {
        $error = "Invalid parcel selected for deletion.";
    }
}

// Fetch Active Riders
$riders = $db->query("
    SELECT r.id AS rider_id, u.name, r.vehicle_number 
    FROM riders r 
    JOIN users u ON r.user_id = u.id 
    WHERE u.deleted_at IS NULL
")->fetchAll();

// Handle Search & Status Filter Logic
$search = trim($_GET['search'] ?? '');
$status_filter = trim($_GET['status_filter'] ?? '');

$sql = "
    SELECT p.*, u.name AS rider_name, MAX(dp.file_path) AS proof_image 
    FROM parcels p 
    LEFT JOIN riders r ON p.assigned_rider_id = r.id 
    LEFT JOIN users u ON r.user_id = u.id 
    LEFT JOIN delivery_photos dp ON p.id = dp.parcel_id
    WHERE p.deleted_at IS NULL
";

$params = [];

if (!empty($status_filter)) {
    $sql .= " AND p.status = :status_filter";
    $params[':status_filter'] = $status_filter;
}

if (!empty($search)) {
    $sql .= " AND (
        p.tracking_number LIKE :search 
        OR p.recipient_name LIKE :search 
        OR p.recipient_phone LIKE :search 
        OR p.delivery_address LIKE :search 
        OR u.name LIKE :search
    )";
    $params[':search'] = "%{$search}%";
}

$sql .= " GROUP BY p.id ORDER BY p.created_at DESC";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$parcels = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($page_title) ?> - Courier Dispatch Portal</title>
    <!-- FontAwesome Icons -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" />
    <!-- Leaflet CSS for Google Maps-like interactive picking -->
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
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

        /* Active Sidebar Tab Style */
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

        .card-badge {
            background-color: #e2e8f0;
            color: #475569;
            padding: 6px 12px;
            border-radius: 6px;
            font-size: 13px;
            font-weight: 600;
        }

        /* SEARCH BAR STYLES */
        .search-form {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .search-input {
            padding: 8px 12px;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            font-size: 14px;
            color: #1e293b;
            outline: none;
            transition: border-color 0.15s ease;
            min-width: 220px;
        }

        .search-input:focus {
            border-color: #0284c7;
            box-shadow: 0 0 0 3px rgba(2, 132, 199, 0.15);
        }

        .btn-clear {
            color: #ef4444;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
            padding: 8px 12px;
            border-radius: 6px;
            background-color: #fee2e2;
            transition: background 0.15s ease;
        }

        .btn-clear:hover {
            background-color: #fecaca;
        }

        /* ALERT MESSAGES */
        .alert {
            padding: 12px 16px;
            border-radius: 6px;
            margin-bottom: 20px;
            font-size: 14px;
        }

        .alert-success {
            background-color: #dcfce7;
            color: #15803d;
            border: 1px solid #bbf7d0;
        }

        .alert-error {
            background-color: #fee2e2;
            color: #b91c1c;
            border: 1px solid #fecaca;
        }

        /* FORM ELEMENTS */
        .form-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 16px;
            margin-bottom: 16px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
            gap: 6px;
            position: relative;
        }

        .form-group.full-width {
            grid-column: span 3;
        }

        .form-group label {
            font-size: 13px;
            font-weight: 600;
            color: #334155;
        }

        .form-group input[type="text"], 
        .form-group select, 
        .form-group textarea {
            width: 100%;
            padding: 9px 12px;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            font-size: 14px;
            color: #1e293b;
            outline: none;
            transition: border-color 0.15s ease;
        }

        .form-group input[type="text"]:focus, 
        .form-group select:focus, 
        .form-group textarea:focus {
            border-color: #0284c7;
            box-shadow: 0 0 0 3px rgba(2, 132, 199, 0.15);
        }

        /* ENHANCED INPUT ICON CONTAINER */
        .input-icon-wrap {
            position: relative;
            display: flex;
            align-items: center;
        }

        .input-icon-wrap input {
            padding-left: 36px !important;
            padding-right: 75px !important;
        }

        .input-icon-wrap .field-icon {
            position: absolute;
            left: 12px;
            color: #94a3b8;
            font-size: 14px;
            pointer-events: none;
            transition: color 0.15s ease;
        }

        .input-icon-wrap input:focus ~ .field-icon {
            color: #0284c7;
        }

        .input-actions-right {
            position: absolute;
            right: 8px;
            display: flex;
            align-items: center;
            gap: 4px;
            z-index: 5;
        }

        .btn-input-action {
            background: none;
            border: none;
            color: #0284c7;
            cursor: pointer;
            font-size: 14px;
            padding: 4px 6px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 4px;
            transition: background 0.15s ease, color 0.15s ease;
        }

        .btn-input-action:hover {
            background-color: #f0f9ff;
            color: #0369a1;
        }

        .input-icon-wrap .loader-icon {
            position: absolute;
            right: 75px;
            color: #0284c7;
            font-size: 13px;
            display: none;
            pointer-events: none;
        }

        /* ADDRESS AUTOCOMPLETE DROPDOWN STYLES */
        .address-dropdown {
            position: absolute;
            top: calc(100% + 4px);
            left: 0;
            right: 0;
            background: #ffffff;
            border: 1px solid #3b82f6;
            border-radius: 8px;
            box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.08), 0 8px 10px -6px rgba(0, 0, 0, 0.04);
            max-height: 280px;
            overflow-y: auto;
            z-index: 9999;
            display: none;
            animation: dropdownFade 0.15s ease-out;
        }

        @keyframes dropdownFade {
            from { opacity: 0; transform: translateY(-4px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .address-dropdown-item {
            padding: 12px 14px;
            font-size: 13.5px;
            color: #334155;
            cursor: pointer;
            border-bottom: 1px solid #e2e8f0;
            display: flex;
            align-items: flex-start;
            gap: 12px;
            line-height: 1.45;
            transition: background 0.12s ease, color 0.12s ease;
        }

        .address-dropdown-item i.fa-location-dot {
            color: #e11d48;
            margin-top: 3px;
            font-size: 14px;
            flex-shrink: 0;
        }

        .address-dropdown-item .addr-content {
            display: flex;
            flex-direction: column;
            gap: 2px;
            overflow: hidden;
        }

        .address-dropdown-item .addr-title {
            font-weight: 700;
            color: #0f172a;
            font-size: 14px;
        }

        .address-dropdown-item .addr-subtitle {
            font-weight: 400;
            color: #64748b;
            font-size: 12.5px;
        }

        .address-dropdown-item:last-child {
            border-bottom: none;
        }

        .address-dropdown-item:hover {
            background-color: #f0f9ff;
        }

        .address-dropdown-item:hover .addr-title {
            color: #0284c7;
        }

        /* GOOGLE MAPS STYLE MAP PICKER MODAL */
        .map-modal {
            display: none;
            position: fixed;
            z-index: 99999;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(15, 23, 42, 0.6);
            align-items: center;
            justify-content: center;
        }

        .map-modal-content {
            background-color: #ffffff;
            border-radius: 12px;
            width: 90%;
            max-width: 750px;
            height: 520px;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.15);
            position: relative;
        }

        .map-modal-header {
            padding: 14px 20px;
            background: #ffffff;
            border-bottom: 1px solid #e2e8f0;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .map-modal-title {
            font-size: 1.1rem;
            font-weight: 700;
            color: #0f172a;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        #interactiveMap {
            flex: 1;
            width: 100%;
            z-index: 1;
        }

        .map-modal-footer {
            padding: 12px 20px;
            background: #ffffff;
            border-top: 1px solid #e2e8f0;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }

        .selected-coords-text {
            font-size: 13px;
            color: #64748b;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 450px;
        }

        .btn-primary {
            background-color: #0284c7;
            color: #ffffff;
            border: none;
            padding: 10px 20px;
            border-radius: 6px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: background 0.15s ease;
        }

        .btn-primary:hover {
            background-color: #0369a1;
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

        .text-green { color: #16a34a; font-weight: 600; }
        .text-pending { color: #dc2626; font-weight: 600; }

        /* PROOF IMAGE THUMBNAIL */
        .proof-thumb {
            width: 40px;
            height: 40px;
            object-fit: cover;
            border-radius: 6px;
            border: 1px solid #cbd5e1;
            cursor: pointer;
            transition: transform 0.15s ease;
        }
        .proof-thumb:hover {
            transform: scale(1.08);
        }

        /* ACTION BUTTONS */
        .action-btns {
            display: flex;
            gap: 6px;
            align-items: center;
        }

        .btn-edit {
            background-color: #f59e0b;
            color: #ffffff;
            border: none;
            padding: 6px 10px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            transition: background 0.15s ease;
        }

        .btn-edit:hover {
            background-color: #d97706;
        }

        .btn-delete {
            background-color: #ef4444;
            color: #ffffff;
            border: none;
            padding: 6px 10px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            transition: background 0.15s ease;
        }

        .btn-delete:hover {
            background-color: #dc2626;
        }

        /* MODAL STYLES FOR EDIT */
        .modal {
            display: none;
            position: fixed;
            z-index: 2000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            overflow: auto;
            background-color: rgba(15, 23, 42, 0.5);
            align-items: center;
            justify-content: center;
        }

        .modal-content {
            background-color: #ffffff;
            padding: 24px;
            border-radius: 12px;
            width: 100%;
            max-width: 650px;
            position: relative;
            box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.1);
            margin: 20px;
        }

        .close-modal {
            position: absolute;
            right: 20px;
            top: 18px;
            font-size: 20px;
            font-weight: bold;
            color: #64748b;
            cursor: pointer;
        }

        .close-modal:hover {
            color: #0f172a;
        }

        @media (max-width: 900px) {
            .form-grid { grid-template-columns: 1fr; }
            .form-group.full-width { grid-column: span 1; }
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
            <a href="parcels.php" class="sidebar-item active">
                <i class="fa-solid fa-box"></i>
                <span>Manage Parcels</span>
            </a>
            <a href="riders.php" class="sidebar-item">
                <i class="fa-solid fa-motorcycle"></i>
                <span>Manage Riders</span>
            </a>
            <a href="reports.php" class="sidebar-item">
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

            <?php if ($message): ?>
                <div class="alert alert-success"><?= htmlspecialchars($message) ?></div>
            <?php endif; ?>
            <?php if ($error): ?>
                <div class="alert alert-error"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <!-- CREATE PARCEL CARD -->
            <div class="card">
                <div class="card-header">
                    <h1 class="card-title">Manage & Dispatch Parcels</h1>
                    <span class="card-badge">Status: Dispatch System Active</span>
                </div>

                <form method="POST">
                    <input type="hidden" name="action" value="create_parcel">
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Recipient Name *</label>
                            <input type="text" name="recipient_name" required placeholder="Enter recipient name">
                        </div>

                        <div class="form-group">
                            <label>Recipient Phone *</label>
                            <input type="text" name="recipient_phone" required placeholder="Enter recipient phone">
                        </div>

                        <div class="form-group">
                            <label>Assign Delivery Rider</label>
                            <select name="assigned_rider_id">
                                <option value="">-- Select Rider --</option>
                                <?php foreach ($riders as $rider): ?>
                                    <option value="<?= $rider['rider_id'] ?>"><?= htmlspecialchars($rider['name'] . " (" . $rider['vehicle_number'] . ")") ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group full-width">
                            <label>Delivery Address *</label>
                            <div class="input-icon-wrap">
                                <i class="fa-solid fa-map-pin field-icon"></i>
                                <input type="text" name="delivery_address" id="create_delivery_address" required autocomplete="off" spellcheck="false" placeholder="Search address, landmark or click map picker...">
                                <i class="fa-solid fa-spinner fa-spin loader-icon" id="create_loader"></i>
                                <div class="input-actions-right">
                                    <button type="button" class="btn-input-action" onclick="openMapPicker('create_delivery_address')" title="Pick Location on Map">
                                        <i class="fa-solid fa-map"></i>
                                    </button>
                                    <button type="button" class="btn-input-action" onclick="useCurrentLocation('create_delivery_address', 'create_loader')" title="Use Current GPS Location">
                                        <i class="fa-solid fa-location-crosshairs"></i>
                                    </button>
                                </div>
                            </div>
                            <div id="create_address_dropdown" class="address-dropdown"></div>
                        </div>
                    </div>

                    <button type="submit" class="btn-primary">
                        <i class="fa-solid fa-plus"></i> Create & Generate Tracking
                    </button>
                </form>
            </div>

            <!-- RECENT ORDERS CARD -->
            <div class="card">
                <div class="card-header">
                    <h2 class="card-title">Recent Delivery Orders</h2>

                    <!-- SEARCH & STATUS FILTER FORM -->
                    <form method="GET" class="search-form">
                        <select name="status_filter" class="search-input" style="min-width: 160px;" onchange="this.form.submit()">
                            <option value="">All Statuses</option>
                            <option value="pending" <?= $status_filter === 'pending' ? 'selected' : '' ?>>Pending</option>
                            <option value="out_for_delivery" <?= $status_filter === 'out_for_delivery' ? 'selected' : '' ?>>Out For Delivery</option>
                            <option value="delivered" <?= $status_filter === 'delivered' ? 'selected' : '' ?>>Delivered</option>
                            <option value="failed" <?= $status_filter === 'failed' ? 'selected' : '' ?>>Failed</option>
                        </select>
                        <input type="text" name="search" class="search-input" value="<?= htmlspecialchars($search) ?>" placeholder="Search tracking, recipient, phone...">
                        <button type="submit" class="btn-primary" style="padding: 8px 14px;">
                            <i class="fa-solid fa-magnifying-glass"></i> Search
                        </button>
                        <?php if (!empty($search) || !empty($status_filter)): ?>
                            <a href="parcels.php" class="btn-clear"><i class="fa-solid fa-xmark"></i> Clear</a>
                        <?php endif; ?>
                    </form>
                </div>

                <div class="table-container">
                    <table>
                        <thead>
                            <tr>
                                <th>Tracking #</th>
                                <th>Recipient</th>
                                <th>Address</th>
                                <th>Status</th>
                                <th>Assigned Rider</th>
                                <th>GPS Geocoded</th>
                                <th>Proof Image</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($parcels)): ?>
                                <tr>
                                    <td colspan="8" style="text-align: center; color: #94a3b8; padding: 20px;">
                                        <?= (!empty($search) || !empty($status_filter)) ? 'No parcels found matching your filter criteria.' : 'No parcel orders found.' ?>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($parcels as $p): 
                                    $proof_url = getProofImageUrl($p['proof_image'] ?? '');
                                ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($p['tracking_number']) ?></strong></td>
                                    <td>
                                        <?= htmlspecialchars($p['recipient_name']) ?>
                                        <span class="phone-subtext"><?= htmlspecialchars($p['recipient_phone']) ?></span>
                                    </td>
                                    <td><?= htmlspecialchars($p['delivery_address']) ?></td>
                                    <td>
                                        <span class="status-badge status-<?= htmlspecialchars($p['status']) ?>">
                                            <?= strtoupper(str_replace('_', ' ', $p['status'])) ?>
                                        </span>
                                    </td>
                                    <td><?= htmlspecialchars($p['rider_name'] ?? 'Unassigned') ?></td>
                                    <td>
                                        <?php if (!empty($p['latitude']) && !empty($p['longitude'])): ?>
                                            <span class="text-green"><i class="fa-solid fa-check"></i> Yes</span>
                                        <?php else: ?>
                                            <span class="text-pending"><i class="fa-solid fa-xmark"></i> Pending</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (!empty($proof_url)): ?>
                                            <a href="../<?= htmlspecialchars($proof_url) ?>" target="_blank" title="View Full Proof Image">
                                                <img src="../<?= htmlspecialchars($proof_url) ?>" alt="Proof" class="proof-thumb">
                                            </a>
                                        <?php else: ?>
                                            <span style="color: #94a3b8; font-size: 12px; font-style: italic;">No upload</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="action-btns">
                                            <button type="button" class="btn-edit" onclick='openEditModal(<?= json_encode($p, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                                                <i class="fa-solid fa-pen-to-square"></i> Edit
                                            </button>
                                            <form method="POST" style="display:inline;" onsubmit="return confirm('Are you sure you want to delete this parcel record?');">
                                                <input type="hidden" name="action" value="delete_parcel">
                                                <input type="hidden" name="parcel_id" value="<?= htmlspecialchars($p['id']) ?>">
                                                <button type="submit" class="btn-delete">
                                                    <i class="fa-solid fa-trash"></i> Delete
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        </main>
    </div>

    <!-- EDIT PARCEL MODAL -->
    <div id="editModal" class="modal">
        <div class="modal-content">
            <span class="close-modal" onclick="closeEditModal()">&times;</span>
            <h2 style="margin-bottom: 16px; font-size: 1.25rem; color: #0f172a;">Edit Parcel Details</h2>
            <form method="POST">
                <input type="hidden" name="action" value="update_parcel">
                <input type="hidden" name="parcel_id" id="edit_parcel_id">
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Recipient Name *</label>
                        <input type="text" name="recipient_name" id="edit_recipient_name" required>
                    </div>

                    <div class="form-group">
                        <label>Recipient Phone *</label>
                        <input type="text" name="recipient_phone" id="edit_recipient_phone" required>
                    </div>

                    <div class="form-group">
                        <label>Delivery Status</label>
                        <select name="status" id="edit_status">
                            <option value="pending">PENDING</option>
                            <option value="out_for_delivery">OUT FOR DELIVERY</option>
                            <option value="delivered">DELIVERED</option>
                            <option value="failed">FAILED</option>
                        </select>
                    </div>

                    <div class="form-group full-width">
                        <label>Assign Delivery Rider</label>
                        <select name="assigned_rider_id" id="edit_assigned_rider_id">
                            <option value="">-- Select Rider --</option>
                            <?php foreach ($riders as $rider): ?>
                                <option value="<?= $rider['rider_id'] ?>"><?= htmlspecialchars($rider['name'] . " (" . $rider['vehicle_number'] . ")") ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group full-width">
                        <label>Delivery Address *</label>
                        <div class="input-icon-wrap">
                            <i class="fa-solid fa-map-pin field-icon"></i>
                            <input type="text" name="delivery_address" id="edit_delivery_address" required autocomplete="off" spellcheck="false">
                            <i class="fa-solid fa-spinner fa-spin loader-icon" id="edit_loader"></i>
                            <div class="input-actions-right">
                                <button type="button" class="btn-input-action" onclick="openMapPicker('edit_delivery_address')" title="Pick Location on Map">
                                    <i class="fa-solid fa-map"></i>
                                </button>
                                <button type="button" class="btn-input-action" onclick="useCurrentLocation('edit_delivery_address', 'edit_loader')" title="Use Current GPS Location">
                                    <i class="fa-solid fa-location-crosshairs"></i>
                                </button>
                            </div>
                        </div>
                        <div id="edit_address_dropdown" class="address-dropdown"></div>
                    </div>

                    <div class="form-group full-width" id="edit_proof_container" style="display: none;">
                        <label>Proof of Delivery Image</label>
                        <div style="margin-top: 4px;">
                            <a id="edit_proof_link" href="#" target="_blank">
                                <img id="edit_proof_img" src="" alt="Proof Image" style="max-height: 120px; border-radius: 6px; border: 1px solid #cbd5e1;">
                            </a>
                        </div>
                    </div>
                </div>

                <div style="text-align: right; margin-top: 12px;">
                    <button type="submit" class="btn-primary">
                        <i class="fa-solid fa-floppy-disk"></i> Save Changes
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- GOOGLE MAPS STYLE INTERACTIVE MAP PICKER MODAL -->
    <div id="mapPickerModal" class="map-modal">
        <div class="map-modal-content">
            <div class="map-modal-header">
                <div class="map-modal-title">
                    <i class="fa-solid fa-map-location-dot" style="color: #0284c7;"></i> Pinpoint Delivery Location
                </div>
                <span class="close-modal" style="position: static;" onclick="closeMapPicker()">&times;</span>
            </div>
            <div id="interactiveMap"></div>
            <div class="map-modal-footer">
                <span id="selectedCoordsDisplay" class="selected-coords-text">Drag the marker or click anywhere on the map...</span>
                <button type="button" class="btn-primary" onclick="confirmMapLocation()">
                    <i class="fa-solid fa-check"></i> Confirm Location
                </button>
            </div>
        </div>
    </div>

    <!-- Leaflet JS CDN -->
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>

    <!-- MODAL, AUTO SEARCH & GOOGLE MAPS STYLE ADDRESS PICKER JS -->
    <script>
        let map = null;
        let marker = null;
        let activeTargetInputId = null;
        let selectedAddressString = '';

        function openEditModal(parcel) {
            document.getElementById('edit_parcel_id').value = parcel.id;
            document.getElementById('edit_recipient_name').value = parcel.recipient_name;
            document.getElementById('edit_recipient_phone').value = parcel.recipient_phone;
            document.getElementById('edit_delivery_address').value = parcel.delivery_address;
            document.getElementById('edit_assigned_rider_id').value = parcel.assigned_rider_id || '';
            document.getElementById('edit_status').value = parcel.status;
            
            let proofContainer = document.getElementById('edit_proof_container');
            if (parcel.proof_image) {
                let cleanPath = parcel.proof_image.startsWith('../') ? parcel.proof_image.substring(3) : parcel.proof_image;
                document.getElementById('edit_proof_img').src = '../' + cleanPath;
                document.getElementById('edit_proof_link').href = '../' + cleanPath;
                proofContainer.style.display = 'block';
            } else {
                proofContainer.style.display = 'none';
            }
            
            document.getElementById('editModal').style.display = 'flex';
        }

        function closeEditModal() {
            document.getElementById('editModal').style.display = 'none';
            document.getElementById('edit_address_dropdown').style.display = 'none';
        }

        window.onclick = function(event) {
            let editModal = document.getElementById('editModal');
            let mapModal = document.getElementById('mapPickerModal');
            if (event.target === editModal) {
                closeEditModal();
            }
            if (event.target === mapModal) {
                closeMapPicker();
            }
        };

        // Initialize Google Maps style Interactive Map Picker
        function openMapPicker(targetInputId) {
            activeTargetInputId = targetInputId;
            document.getElementById('mapPickerModal').style.display = 'flex';

            const defaultLat = 3.1390; // Default center (Kuala Lumpur)
            const defaultLng = 101.6869;

            setTimeout(() => {
                if (!map) {
                    map = L.map('interactiveMap').setView([defaultLat, defaultLng], 14);
                    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                        maxZoom: 19,
                        attribution: '© OpenStreetMap contributors'
                    }).addTo(map);

                    marker = L.marker([defaultLat, defaultLng], { draggable: true }).addTo(map);

                    marker.on('dragend', function(e) {
                        const pos = marker.getLatLng();
                        updateAddressFromLatLng(pos.lat, pos.lng);
                    });

                    map.on('click', function(e) {
                        marker.setLatLng(e.latlng);
                        updateAddressFromLatLng(e.latlng.lat, e.latlng.lng);
                    });
                } else {
                    map.invalidateSize();
                }

                // Try setting initial position from input or geolocation
                const inputVal = document.getElementById(targetInputId).value;
                if (inputVal && inputVal.includes(',')) {
                    let parts = inputVal.split(',');
                    let lat = parseFloat(parts[0]);
                    let lng = parseFloat(parts[1]);
                    if (!isNaN(lat) && !isNaN(lng)) {
                        map.setView([lat, lng], 16);
                        marker.setLatLng([lat, lng]);
                        updateAddressFromLatLng(lat, lng);
                        return;
                    }
                }

                if (navigator.geolocation) {
                    navigator.geolocation.getCurrentPosition(
                        function(position) {
                            const lat = position.coords.latitude;
                            const lng = position.coords.longitude;
                            map.setView([lat, lng], 16);
                            marker.setLatLng([lat, lng]);
                            updateAddressFromLatLng(lat, lng);
                        },
                        function() {
                            updateAddressFromLatLng(defaultLat, defaultLng);
                        },
                        { timeout: 7000 }
                    );
                } else {
                    updateAddressFromLatLng(defaultLat, defaultLng);
                }
            }, 150);
        }

        function closeMapPicker() {
            document.getElementById('mapPickerModal').style.display = 'none';
        }

        function updateAddressFromLatLng(lat, lng) {
            const displayEl = document.getElementById('selectedCoordsDisplay');
            displayEl.innerHTML = `<i class="fa-solid fa-spinner fa-spin"></i> Finding address for (${lat.toFixed(5)}, ${lng.toFixed(5)})...`;

            const revUrl = `https://nominatim.openstreetmap.org/reverse?format=json&zoom=18&addressdetails=1&accept-language=en&lat=${lat}&lon=${lng}`;
            fetch(revUrl, { headers: { 'User-Agent': 'ParcelApp/1.0' } })
                .then(res => res.json())
                .then(data => {
                    if (data && data.display_name) {
                        selectedAddressString = data.display_name;
                        displayEl.textContent = selectedAddressString;
                    } else {
                        selectedAddressString = `${lat.toFixed(6)}, ${lng.toFixed(6)}`;
                        displayEl.textContent = selectedAddressString;
                    }
                })
                .catch(() => {
                    selectedAddressString = `${lat.toFixed(6)}, ${lng.toFixed(6)}`;
                    displayEl.textContent = selectedAddressString;
                });
        }

        function confirmMapLocation() {
            if (activeTargetInputId && selectedAddressString) {
                document.getElementById(activeTargetInputId).value = selectedAddressString;
            }
            closeMapPicker();
        }

        // Enhanced Geolocation: Use current location button handler with robust GPS & multi-source IP fallback
        function useCurrentLocation(inputFieldId, loaderId) {
            const inputField = document.getElementById(inputFieldId);
            const loader = document.getElementById(loaderId);

            if (!navigator.geolocation) {
                fetchIPLocation(inputField, loader);
                return;
            }

            if (loader) loader.style.display = 'block';

            navigator.geolocation.getCurrentPosition(
                function(position) {
                    const lat = position.coords.latitude;
                    const lng = position.coords.longitude;
                    reverseGeocodeCoordinates(lat, lng, inputField, loader);
                },
                function(error) {
                    console.warn('Browser GPS permission denied or HTTP insecure context. Falling back to robust IP location lookup...', error);
                    fetchIPLocation(inputField, loader);
                },
                { 
                    timeout: 15000, 
                    enableHighAccuracy: true, 
                    maximumAge: 0 
                }
            );
        }

        function reverseGeocodeCoordinates(lat, lng, inputField, loader) {
            const revUrl = `https://nominatim.openstreetmap.org/reverse?format=json&zoom=18&addressdetails=1&accept-language=en&lat=${lat}&lon=${lng}`;

            fetch(revUrl, {
                headers: {
                    'User-Agent': 'ParcelApp/1.0'
                }
            })
            .then(response => response.json())
            .then(data => {
                if (loader) loader.style.display = 'none';
                if (data && data.display_name) {
                    inputField.value = data.display_name;
                } else {
                    inputField.value = `${lat}, ${lng}`;
                }
            })
            .catch(error => {
                if (loader) loader.style.display = 'none';
                console.error('Reverse geocoding error:', error);
                inputField.value = `${lat}, ${lng}`;
            });
        }

        function fetchIPLocation(inputField, loader) {
            fetch('https://ipwho.is/')
                .then(response => response.json())
                .then(data => {
                    if (data && data.success && data.latitude && data.longitude) {
                        reverseGeocodeCoordinates(data.latitude, data.longitude, inputField, loader);
                    } else {
                        return fetch('https://ipapi.co/json/')
                            .then(res => res.json())
                            .then(ipapiData => {
                                if (ipapiData && ipapiData.latitude && ipapiData.longitude) {
                                    reverseGeocodeCoordinates(ipapiData.latitude, ipapiData.longitude, inputField, loader);
                                } else {
                                    throw new Error('All IP providers failed');
                                }
                            });
                    }
                })
                .catch(err => {
                    if (loader) loader.style.display = 'none';
                    console.error('IP geolocation fallback error:', err);
                    alert('Unable to automatically detect location due to browser security or network restrictions. Please use the Map Picker icon to pin your exact location manually.');
                });
        }

        function setupAddressAutocomplete(inputElementId, dropdownElementId, loaderElementId) {
            const inputField = document.getElementById(inputElementId);
            const dropdown = document.getElementById(dropdownElementId);
            const loader = document.getElementById(loaderElementId);
            let debounceTimer;

            if (!inputField || !dropdown) return;

            inputField.addEventListener('input', function() {
                const query = this.value.trim();
                clearTimeout(debounceTimer);

                if (query.length < 2) {
                    dropdown.style.display = 'none';
                    if (loader) loader.style.display = 'none';
                    return;
                }

                if (loader) loader.style.display = 'block';

                debounceTimer = setTimeout(() => {
                    const url = `https://nominatim.openstreetmap.org/search?format=json&accept-language=en&countrycodes=my&q=${encodeURIComponent(query)}&limit=50`;
                    
                    fetch(url, {
                        headers: {
                            'User-Agent': 'ParcelApp/1.0'
                        }
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (loader) loader.style.display = 'none';
                        dropdown.innerHTML = '';
                        if (data && data.length > 0) {
                            data.forEach(item => {
                                let parts = item.display_name.split(',');
                                let primaryName = parts[0].trim();
                                let fullAddress = parts.slice(1).join(',').trim();

                                const div = document.createElement('div');
                                div.className = 'address-dropdown-item';
                                div.innerHTML = `
                                    <i class="fa-solid fa-location-dot"></i>
                                    <div class="addr-content">
                                        <span class="addr-title">${primaryName}</span>
                                        <span class="addr-subtitle">${fullAddress}</span>
                                    </div>
                                `;
                                div.addEventListener('click', function() {
                                    inputField.value = item.display_name;
                                    dropdown.style.display = 'none';
                                });
                                dropdown.appendChild(div);
                            });
                            dropdown.style.display = 'block';
                        } else {
                            dropdown.style.display = 'none';
                        }
                    })
                    .catch(error => {
                        if (loader) loader.style.display = 'none';
                        console.error('Autocomplete error:', error);
                        dropdown.style.display = 'none';
                    });
                }, 350);
            });

            document.addEventListener('click', function(e) {
                if (!inputField.contains(e.target) && !dropdown.contains(e.target)) {
                    dropdown.style.display = 'none';
                }
            });
        }

        document.addEventListener('DOMContentLoaded', function() {
            setupAddressAutocomplete('create_delivery_address', 'create_address_dropdown', 'create_loader');
            setupAddressAutocomplete('edit_delivery_address', 'edit_address_dropdown', 'edit_loader');
        });

        const searchInput = document.querySelector('input[name="search"].search-input');
        if (searchInput) {
            if (searchInput.value) {
                searchInput.focus();
                searchInput.setSelectionRange(searchInput.value.length, searchInput.value.length);
            }
            
            let debounceTimer;
            searchInput.addEventListener('input', function() {
                clearTimeout(debounceTimer);
                const field = this;
                debounceTimer = setTimeout(function() {
                    field.form.submit();
                }, 400);
            });
        }
    </script>

</body>
</html>