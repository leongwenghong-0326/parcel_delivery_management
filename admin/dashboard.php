<?php
$page_title = "Live Navigation Radar";

// -------------------------------------------------------------
// Database Connection
// -------------------------------------------------------------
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

// -------------------------------------------------------------
// AJAX Endpoint: Returns JSON of ALL ONLINE riders
// -------------------------------------------------------------
if (isset($_GET['action']) && $_GET['action'] === 'get_online_riders') {
    header('Content-Type: application/json');
    
    try {
        // Query uses a subquery for active parcel to ensure EXACTLY 1 ROW per online rider
        $sql = "
            SELECT 
                r.id AS rider_id, 
                u.name, 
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
            WHERE r.is_online = 1 
              AND r.deleted_at IS NULL 
              AND u.deleted_at IS NULL
            ORDER BY u.name ASC
        ";

        $stmt = $db->query($sql);
        $online_riders = $stmt->fetchAll();

        echo json_encode(['status' => 'success', 'data' => $online_riders]);
    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    }
    exit;
}

// -------------------------------------------------------------
// Initial Data Fetch
// -------------------------------------------------------------
$online_count = $db->query("SELECT COUNT(*) FROM riders WHERE is_online = 1 AND deleted_at IS NULL")->fetchColumn();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($page_title) ?> - Courier Dispatch Portal</title>
    
    <!-- FontAwesome, Leaflet & Leaflet Routing Machine CSS -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" />
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <link rel="stylesheet" href="https://unpkg.com/leaflet-routing-machine@3.2.12/dist/leaflet-routing-machine.css" />

    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; background-color: #f0f4f8; color: #1e293b; display: flex; flex-direction: column; min-height: 100vh; }
        
        .navbar { background-color: #1e242b; color: #ffffff; height: 56px; display: flex; align-items: center; justify-content: space-between; padding: 0 20px; position: sticky; top: 0; z-index: 1000; }
        .navbar-brand { font-size: 1.15rem; font-weight: 700; display: flex; align-items: center; gap: 10px; color: #ffffff; text-decoration: none; }
        .navbar-user { display: flex; align-items: center; gap: 16px; font-size: 14px; }
        .btn-logout { background-color: #ef4444; color: #ffffff; padding: 6px 14px; border-radius: 6px; text-decoration: none; font-size: 13px; font-weight: 600; display: flex; align-items: center; gap: 6px; }

        .app-container { display: flex; flex: 1; }
        .sidebar { width: 220px; background-color: #ffffff; padding: 16px 12px; display: flex; flex-direction: column; gap: 4px; border-right: 1px solid #e2e8f0; min-height: calc(100vh - 56px); }
        .sidebar-item { display: flex; align-items: center; gap: 12px; padding: 10px 14px; color: #475569; text-decoration: none; font-weight: 500; font-size: 14px; border-radius: 8px; }
        .sidebar-item.active { background-color: #e0f2fe; color: #0284c7; font-weight: 600; }

        .main-content { flex: 1; padding: 24px; background-color: #f0f4f8; }

        .card { background: #ffffff; border-radius: 12px; padding: 20px; border: 1px solid #e2e8f0; margin-bottom: 24px; }
        .card-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; }
        .card-title { font-size: 1.35rem; font-weight: 700; color: #0f172a; }
        .badge-online-fleet { background-color: #dcfce7; color: #15803d; padding: 6px 14px; border-radius: 20px; font-size: 13px; font-weight: 700; display: flex; align-items: center; gap: 8px; }

        .radar-status-bar { display: flex; align-items: center; justify-content: space-between; background-color: #f1f5f9; padding: 8px 14px; border-radius: 8px; font-size: 13px; font-weight: 600; color: #475569; margin-bottom: 16px; }
        .pulse-dot { width: 10px; height: 10px; background-color: #10b981; border-radius: 50%; display: inline-block; animation: pulse 1.8s infinite; }

        .route-distance-banner {
            background-color: #eff6ff;
            border: 1px solid #bfdbfe;
            border-radius: 8px;
            padding: 12px 16px;
            margin-bottom: 16px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            color: #1e40af;
            font-weight: 700;
            font-size: 15px;
        }

        @keyframes pulse {
            0% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.7); }
            70% { transform: scale(1); box-shadow: 0 0 0 8px rgba(16, 185, 129, 0); }
            100% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); }
        }

        #radar-map { width: 100%; height: 580px; border-radius: 10px; border: 1px solid #cbd5e1; z-index: 1; }

        .rider-popup { font-size: 13px; line-height: 1.5; }
        .rider-popup h4 { font-size: 15px; color: #0284c7; margin-bottom: 4px; display: flex; align-items: center; gap: 6px; }
        .rider-popup .status-tag { display: inline-block; padding: 2px 6px; background-color: #e0f2fe; color: #0369a1; border-radius: 4px; font-weight: 600; font-size: 11px; margin-top: 4px; }

        .leaflet-routing-container { display: none !important; }
    </style>
</head>
<body>

    <header class="navbar">
        <a href="dashboard.php" class="navbar-brand">
            <i class="fa-solid fa-boxes-packing"></i>
            <span>Courier Dispatch Portal</span>
        </a>
        <div class="navbar-user">
            <span><i class="fa-solid fa-circle-user"></i> System Admin</span>
            <a href="../logout.php" class="btn-logout"><i class="fa-solid fa-right-from-bracket"></i> Logout</a>
        </div>
    </header>

    <div class="app-container">
        <aside class="sidebar">
            <a href="dashboard.php" class="sidebar-item active"><i class="fa-solid fa-map-location-dot"></i><span>Live Radar</span></a>
            <a href="parcels.php" class="sidebar-item"><i class="fa-solid fa-box"></i><span>Manage Parcels</span></a>
            <a href="riders.php" class="sidebar-item"><i class="fa-solid fa-motorcycle"></i><span>Manage Riders</span></a>
            <a href="audit_logs.php" class="sidebar-item"><i class="fa-solid fa-clock-rotate-left"></i><span>Audit Logs</span></a>
        </aside>

        <main class="main-content">
            <div class="card">
                <div class="card-header">
                    <h1 class="card-title"><i class="fa-solid fa-route"></i> Live Fleet Navigation Radar</h1>
                    <div class="badge-online-fleet">
                        <span class="pulse-dot"></span>
                        Riders Online: <span id="online-rider-counter"><?= (int)$online_count ?></span>
                    </div>
                </div>

                <div class="radar-status-bar">
                    <span><i class="fa-solid fa-radar" style="color:#0284c7;"></i> Status: Live Radar Operational (Auto-refreshing every 5s)</span>
                    <span style="background: #e2e8f0; padding: 3px 8px; border-radius: 6px; font-size: 11px;">Auto-refreshing GPS</span>
                </div>

                <div id="route-distance-card" class="route-distance-banner" style="display: none;">
                    <span id="route-distance-label"><i class="fa-solid fa-route"></i> Active Route to Recipient</span>
                    <span id="route-distance-text"><i class="fa-solid fa-spinner fa-spin"></i> Calculating road distance...</span>
                </div>

                <div id="radar-map"></div>
            </div>
        </main>
    </div>

    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <script src="https://unpkg.com/leaflet-routing-machine@3.2.12/dist/leaflet-routing-machine.js"></script>
    
    <script>
        const map = L.map('radar-map').setView([5.37780000, 100.39960000], 13);

        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '© OpenStreetMap contributors'
        }).addTo(map);

        const activeMarkers = {};
        let activeRouteControls = [];
        let selectedRiderId = null;

        const riderIcon = L.divIcon({
            className: 'custom-rider-icon',
            html: `<div style="
                background-color: #0284c7;
                color: #ffffff;
                width: 36px;
                height: 36px;
                border-radius: 50%;
                display: flex;
                align-items: center;
                justify-content: center;
                border: 3px solid #ffffff;
                box-shadow: 0 2px 6px rgba(0,0,0,0.3);
                font-size: 16px;">
                <i class="fa-solid fa-motorcycle"></i>
            </div>`,
            iconSize: [36, 36],
            iconAnchor: [18, 18],
            popupAnchor: [0, -18]
        });

        const recipientIcon = L.divIcon({
            className: 'custom-recipient-icon',
            html: `<div style="
                background-color: #ef4444;
                color: #ffffff;
                width: 36px;
                height: 36px;
                border-radius: 50%;
                display: flex;
                align-items: center;
                justify-content: center;
                border: 3px solid #ffffff;
                box-shadow: 0 2px 6px rgba(0,0,0,0.3);
                font-size: 18px;">
                <i class="fa-solid fa-location-dot"></i>
            </div>`,
            iconSize: [36, 36],
            iconAnchor: [18, 18],
            popupAnchor: [0, -18]
        });

        async function updateRadarMap() {
            try {
                const response = await fetch('dashboard.php?action=get_online_riders');
                const result = await response.json();

                if (result.status !== 'success') return;

                const onlineRiders = result.data;
                const activeRiderIds = new Set();

                // Clear active navigation routes
                activeRouteControls.forEach(control => map.removeControl(control));
                activeRouteControls = [];

                document.getElementById('online-rider-counter').innerText = onlineRiders.length;

                let hasActiveRoute = false;

                for (let index = 0; index < onlineRiders.length; index++) {
                    const rider = onlineRiders[index];
                    const riderId = rider.rider_id;
                    
                    let lat = parseFloat(rider.latitude);
                    let lng = parseFloat(rider.longitude);

                    if (isNaN(lat) || isNaN(lng)) continue;

                    // Apply coordinate offset to prevent riders from stacking on top of each other if they share coordinates
                    const angle = index * (2 * Math.PI / Math.max(onlineRiders.length, 1));
                    const radius = 0.0012; // ~100 meters spacing offset
                    let displayLat = lat + (Math.sin(angle) * radius);
                    let displayLng = lng + (Math.cos(angle) * radius);

                    activeRiderIds.add(riderId);

                    const popupContent = `
                        <div class="rider-popup">
                            <h4><i class="fa-solid fa-motorcycle"></i> ${escapeHtml(rider.name)}</h4>
                            <p><strong>Vehicle:</strong> ${escapeHtml(rider.vehicle_number)}</p>
                            <p><strong>Phone:</strong> ${escapeHtml(rider.phone || 'N/A')}</p>
                            <p><strong>Active Parcels:</strong> ${rider.active_deliveries}</p>
                            <span class="status-tag">Status: ${rider.active_deliveries > 0 ? 'On Delivery' : 'Idle / Available'}</span>
                        </div>
                    `;

                    // Create or update Rider Marker
                    if (activeMarkers[riderId]) {
                        activeMarkers[riderId].setLatLng([displayLat, displayLng]);
                        activeMarkers[riderId].getPopup().setContent(popupContent);
                    } else {
                        const marker = L.marker([displayLat, displayLng], { icon: riderIcon })
                            .addTo(map)
                            .bindPopup(popupContent);

                        // The admin chooses which rider's route distance to view.
                        marker.on('click', function() {
                            selectedRiderId = riderId;
                            updateRadarMap();
                        });

                        activeMarkers[riderId] = marker;
                    }

                    // Plot and calculate the route only for the rider icon selected by the admin.
                    if (selectedRiderId === riderId && rider.parcel_id && (rider.dest_latitude || rider.delivery_address)) {
                        hasActiveRoute = true;
                        document.getElementById('route-distance-card').style.display = 'flex';
                        document.getElementById('route-distance-label').innerHTML =
                            `<i class="fa-solid fa-route"></i> ${escapeHtml(rider.name)}'s Route to Recipient`;
                        document.getElementById('route-distance-text').innerHTML =
                            '<i class="fa-solid fa-spinner fa-spin"></i> Calculating road distance...';

                        const plotNavigationLine = (destLat, destLng) => {
                            const routingControl = L.Routing.control({
                                waypoints: [
                                    L.latLng(displayLat, displayLng),
                                    L.latLng(destLat, destLng)
                                ],
                                routeWhileDragging: false,
                                addWaypoints: false,
                                draggableWaypoints: false,
                                fitSelectedRoutes: false,
                                createMarker: function(i, wp) {
                                    if (i === 0) {
                                        return L.marker(wp.latLng, { icon: riderIcon }).bindPopup(`<b>Rider:</b> ${escapeHtml(rider.name)}`);
                                    } else {
                                        return L.marker(wp.latLng, { icon: recipientIcon }).bindPopup(`<b>Recipient:</b> ${escapeHtml(rider.recipient_name)}<br>${escapeHtml(rider.delivery_address)}`);
                                    }
                                },
                                lineOptions: {
                                    styles: [{ color: '#0284c7', opacity: 0.85, weight: 6 }]
                                }
                            }).addTo(map);

                            activeRouteControls.push(routingControl);

                            routingControl.on('routesfound', function(e) {
                                const routes = e.routes;
                                const summary = routes[0].summary;
                                const distanceKm = (summary.totalDistance / 1000).toFixed(2);
                                const timeMins = Math.round(summary.totalTime / 60);

                                document.getElementById('route-distance-text').innerHTML = 
                                    `${distanceKm} km (${timeMins} mins away)`;
                            });
                        };

                        if (rider.dest_latitude && rider.dest_longitude && parseFloat(rider.dest_latitude) !== 0) {
                            plotNavigationLine(parseFloat(rider.dest_latitude), parseFloat(rider.dest_longitude));
                        } else if (rider.delivery_address) {
                            try {
                                const geoRes = await fetch(`https://nominatim.openstreetmap.org/search?format=json&q=${encodeURIComponent(rider.delivery_address)}`);
                                const geoData = await geoRes.json();
                                if (geoData && geoData.length > 0) {
                                    plotNavigationLine(parseFloat(geoData[0].lat), parseFloat(geoData[0].lon));
                                }
                            } catch (err) {
                                console.error("Geocoding address error:", err);
                            }
                        }
                    }
                }

                if (!hasActiveRoute) {
                    document.getElementById('route-distance-card').style.display = 'none';
                }

                // Clean up markers for offline riders
                Object.keys(activeMarkers).forEach(riderId => {
                    if (!activeRiderIds.has(riderId)) {
                        map.removeLayer(activeMarkers[riderId]);
                        delete activeMarkers[riderId];
                    }
                });

                // Clear a selection only when its rider is no longer online.
                if (selectedRiderId && !activeRiderIds.has(selectedRiderId)) {
                    selectedRiderId = null;
                }

            } catch (error) {
                console.error('Error updating live radar:', error);
            }
        }

        function escapeHtml(text) {
            return String(text || '').replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
        }

        updateRadarMap();
        setInterval(updateRadarMap, 5000);
    </script>
</body>
</html>
