# Parcel Delivery System
Admin + rider courier app with live GPS fleet tracking, parcel dispatch, delivery proof photos, and activity reports.

## 快速开始（XAMPP）
1. 把项目放在 `C:\xampp\htdocs\delivery_management2`
2. 在 phpMyAdmin 新建数据库 `parcel_db`，导入根目录的 `schema.sql`
3. 复制 `config/db.example.php` 为 `config/db.php`，填入 MySQL 账号（以及可选的 ORS API key）
4. 启动 XAMPP 的 Apache + MySQL
5. 打开 http://localhost/delivery_management2/login.php
6. 用下方 Demo 账号登录（或使用 `schema.sql` 种子账号）
7. Admin：注册骑手、创建包裹、在 Live Radar 看实时位置
8. Rider：上线值班、接单、更新状态、上传送达照片

> `config/db.php` 和 `uploads/` 已加入 `.gitignore`，不会再推到 GitHub。

### Demo accounts
| Role  | Email               | Password  |
|-------|---------------------|-----------|
| Admin | `admin@courier.com` | `admin123` |
| Rider | `john@gmail.com`    | `john123`  |

> Schema 种子里还有 `rider@courier.com`。若登录页 Demo 账号不存在，请在 Admin → Manage Riders 里重新注册骑手。

## Features
- Role-based login (`admin` / `rider`) with session auth
- Admin live fleet map (Leaflet) with online rider GPS markers
- Create parcels, generate tracking numbers, assign riders
- Address search / map picker with geocoded lat/lng
- Rider duty toggle (online / offline) and live navigation map
- Parcel lifecycle: `pending` → `out_for_delivery` → `delivered` / `failed`
- Camera delivery proof photos stored under `uploads/delivery_proofs/`
- Fleet rider registration (vehicle plate, phone, default password)
- Delivery activity reports with date / status / rider filters
- Export CSV and print report
- System audit & activity logs (action, details, IP)
- Rider profile: photo, contact, vehicle, password change

## Screenshots

| Login | Live Fleet Radar |
|:---:|:---:|
| ![Login](docs/screenshots/01-login.png) | ![Live Fleet Radar](docs/screenshots/02-live-fleet-navigation-radar.png) |

| Manage & Dispatch Parcels | Manage Fleet Riders |
|:---:|:---:|
| ![Parcels](docs/screenshots/03-manage-dispatch-parcels.png) | ![Riders](docs/screenshots/04-manage-fleet-riders.png) |

| System Audit Logs | Rider Delivery Portal |
|:---:|:---:|
| ![Audit Logs](docs/screenshots/05-system-audit-logs.png) | ![Rider Portal](docs/screenshots/06-rider-delivery-portal.png) |

| Profile Settings | Delivery Activity Reports |
|:---:|:---:|
| ![Profile](docs/screenshots/07-profile-settings.png) | ![Reports](docs/screenshots/08-delivery-activity-reports.png) |

## Folder structure
```
delivery_management2/
├── admin/                 Admin pages (radar, parcels, riders, reports, audit)
├── api/                   JSON endpoints (parcels, GPS, search)
├── assets/css & js        UI styles + map / GPS / camera scripts
├── config/db.php          MySQL connection settings
├── docs/screenshots/      UI screenshots for this README
├── includes/              Auth, helpers, shared header
├── rider/                 Rider portal (dashboard, parcel detail, profile)
├── uploads/               Delivery proofs + profile images
├── login.php
├── logout.php
└── schema.sql             Tables + seed admin/rider
```

## 1. XAMPP setup
1. Copy this folder to `C:\xampp\htdocs\delivery_management2`
2. Start **Apache** and **MySQL** in XAMPP
3. Open phpMyAdmin → create database `parcel_db` → Import `schema.sql`
4. Copy `config/db.example.php` → `config/db.php` and edit credentials
5. Typical local values:
   - Host: `localhost`
   - Database: `parcel_db`
   - User: `root`
   - Password: empty (or your MySQL password)
6. Open: http://localhost/delivery_management2/login.php

## 2. Admin workflow
1. Login as admin
2. **Manage Fleet Riders** → register riders (default password `rider123` if left blank)
3. **Manage & Dispatch Parcels** → enter recipient, phone, address, assign rider → **Create & Generate Tracking**
4. **Live Fleet Navigation Radar** → watch online riders (map auto-refreshes)
5. **Delivery Activity Reports** → filter by date / status / rider, export CSV or print
6. **System Audit Logs** → review create / toggle / delete events

Parcel status colors:
- Pending
- Out for delivery
- Delivered
- Failed

## 3. Rider workflow
1. Login as rider
2. Set **Duty Status** to Online so GPS / assignments are active
3. View active order on the live map (current position + destination)
4. Open parcel detail → update status
5. When marking **Delivered**, capture / upload a proof photo
6. **Profile** → update photo, phone, vehicle plate, or password

## 4. Maps & GPS
- Maps use [Leaflet](https://leafletjs.com/) + OpenStreetMap tiles
- Rider location is posted via `api/update_location.php`
- Admin radar loads online riders via `api/get_rider_locations.php` / dashboard AJAX
- Delivery addresses can be geocoded for destination markers
- Browser location permission is required on the rider device for live GPS

## 5. Default ports / PHP
- App URL: http://localhost/delivery_management2/
- Login: http://localhost/delivery_management2/login.php
- PHP PDO MySQL must be enabled
- `uploads/` must be writable by Apache for proofs and profile images

To reset the database: drop `parcel_db` in phpMyAdmin, recreate it, and re-import `schema.sql`.

## System flow
1. Admin logs in and registers riders
2. Admin creates a parcel and assigns a rider
3. Rider goes Online; GPS points are stored in `rider_locations`
4. Admin Live Radar shows online riders on the map
5. Rider updates parcel status and uploads delivery proof
6. Status history + audit logs record the change
7. Reports summarize delivered / pending / failed activity

## Security notes
- Roles are limited to `admin` and `rider`
- Passwords are stored with `password_hash()` / verified with `password_verify()`
- Soft deletes use `deleted_at` on users, riders, and parcels
- `config/db.php` is gitignored — only commit `config/db.example.php`
- Delivery proofs and profile photos under `uploads/` are gitignored
- API keys (e.g. OpenRouteService) belong in `config/db.php`, never in page source
- Do not commit real production passwords or third-party secrets

## License

This project is licensed under the [MIT License](LICENSE).
