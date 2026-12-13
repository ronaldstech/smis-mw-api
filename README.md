# SMIS PHP backend

The backend is split by responsibility. `index.php` is the front controller; `src/Http` handles JSON, CORS and sessions; `src/Database` handles PDO and user queries; `src/Auth` implements sign-in and session endpoints; and `config/config.php` reads database and allowed-origin settings from environment variables.

## XAMPP setup

1. Copy this `backend` folder into `C:\xampp\htdocs\smis-backend` so `index.php`, `config`, `src` and `database` sit together.
2. In phpMyAdmin, select the database you already created and import `database/schema.sql`.
3. Set `SMIS_DB_NAME`, `SMIS_DB_USER` and `SMIS_DB_PASSWORD` in the Apache/PHP environment to match that database. Defaults are `smis_mw`, `root` and a blank password. You can also edit `config/config.php` if your local XAMPP setup does not load environment variables.
4. The default allowed frontend origins are `http://localhost:5173` and `http://127.0.0.1:5173`. Set `SMIS_ALLOWED_ORIGINS` to a comma-separated list of exact origins for your setup.
5. Start Apache and MySQL. The frontend calls `http://localhost/smis-backend/index.php` by default; set `VITE_API_URL` in the frontend `.env` file to override it.

## Routes

- `POST /smis-backend/index.php` with JSON `{ "email": "...", "password": "..." }` signs in and starts a PHP session.
- `GET /smis-backend/index.php?action=me` returns the current session user.
- `POST /smis-backend/index.php?action=logout` signs out.

Create accounts using `password_hash($password, PASSWORD_DEFAULT)` and store the result in `users.password_hash`. Never store plain text passwords. Use HTTPS in production and restrict `SMIS_ALLOWED_ORIGINS` to the frontend's exact origin.
