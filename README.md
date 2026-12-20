# SMIS PHP backend

The backend is split by responsibility. `index.php` is the front controller; `src/Http` handles JSON, CORS and sessions; `src/Database` handles PDO and user queries; `src/Auth` implements sign-in and session endpoints; and `config/config.php` reads database and allowed-origin settings from environment variables, with an optional local password file.

## XAMPP setup

1. Copy this `backend` folder into `C:\xampp\htdocs\smis-backend` so `index.php`, `config`, `src` and `database` sit together.
2. In phpMyAdmin, create/select the `smis_mw` database and import `database/schema.sql`.
3. In the ignored `config/database.local.php`, set `'database_environment' => 'development'`. This selects the XAMPP defaults: host `localhost`, database `smis_mw`, user `root`, and a blank password. Override these with `SMIS_DB_NAME`, `SMIS_DB_USER`, and `SMIS_DB_PASSWORD` if your local MySQL setup differs.
4. The default allowed frontend origins are `http://localhost:5173`, `http://127.0.0.1:5173`, `https://smis-mw.online`, and `https://www.smis-mw.online`. Set `SMIS_ALLOWED_ORIGINS` to a comma-separated list of exact origins for your setup.
5. Start Apache and MySQL. The frontend calls `http://localhost/smis-backend/index.php` by default; set `VITE_API_URL` in the frontend `.env` file to override it.

## Production database configuration

The hosted database defaults are already set in `config/config.php`:

- Host: `localhost`
- Database: `ljughtze_smis_mw`
- User: `ljughtze_smis_mw`

In DirectAdmin File Manager, copy `config/database.local.php.example` to `config/database.local.php`, keep `database_environment` set to `production`, and replace the password placeholder. `database.local.php` is ignored by Git so the password is not committed. Keep that file private. The host, database name, and user can be overridden with `SMIS_DB_HOST`, `SMIS_DB_NAME`, and `SMIS_DB_USER` if your host changes them. Import the updated `database/schema.sql` into the hosted database to create any missing tables, including `activity_logs`; its `CREATE TABLE IF NOT EXISTS` statement leaves existing tables unchanged. Also set `SMIS_ALLOWED_ORIGINS` to the exact HTTPS origin(s) of the production frontend if your host supports environment variables. Configure the frontend's `VITE_API_URL` with an HTTPS API URL; browsers block API requests over HTTP from an HTTPS page.

## Routes

- `GET /smis-backend/index.php?action=health` checks the database connection and returns a generic status.
- `POST /smis-backend/index.php` with JSON `{ "email": "...", "password": "..." }` signs in and starts a PHP session.
- `GET /smis-backend/index.php?action=me` returns the current session user.
- `POST /smis-backend/index.php?action=logout` signs out.
- `GET /smis-backend/index.php?action=subjects&school_mode=day|open` lists subjects for the selected mode; POST actions `subjects/create`, `subjects/update`, and `subjects/delete` provide CRUD operations.
- `GET /smis-backend/index.php?action=grading-keys&school_mode=day|open` lists grading keys; POST actions `grading-keys/create`, `grading-keys/update`, and `grading-keys/delete` provide CRUD operations scoped to the selected school and mode.

## School modes

School data routes accept `school_mode=day` or `school_mode=open`; omitted mode defaults to `day`. Schools and staff are shared between modes. Students, subjects, classes, academic years, and grading keys store their own mode, and list and mutation routes operate only on records in the requested mode. Existing mode-specific records are migrated to `day` by default when the backend starts; the SQL schema includes mode columns for new installations. Grading keys also validate school access and reject overlapping score ranges within a school's selected mode.

Create accounts using `password_hash($password, PASSWORD_DEFAULT)` and store the result in `users.password_hash`. Never store plain text passwords. Use HTTPS in production and restrict `SMIS_ALLOWED_ORIGINS` to the frontend's exact origin.
