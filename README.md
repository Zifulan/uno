# UNO Online — PHP Multiplayer

A fully-featured online multiplayer UNO card game built with vanilla PHP 8.1+, SQLite/MySQL, and vanilla HTML/CSS/JavaScript. No frameworks, no Composer, no npm.

---

## Prerequisites

- **PHP 8.1+** with the following extensions:
  - `pdo_sqlite` (for SQLite, recommended) **or** `pdo_mysql` (for MySQL)
  - `session`
- **Web server:** Apache with `mod_rewrite` **or** Nginx
- **Permissions:** write access to the `db/` directory

---

## Install

1. **Upload** the `uno/` folder to your web root or a subdirectory (e.g. `/var/www/html/uno`).

2. **Edit `config.php`:**
   ```php
   define('BASE_URL', 'https://yourdomain.com/uno'); // ← set this
   define('DB_TYPE', 'sqlite');                        // or 'mysql'
   ```

3. **Initialize the database:**
   ```bash
   php db/init.php
   ```

4. **Set permissions** on the `db/` directory so PHP can write to it:
   ```bash
   chmod 775 db/
   chown www-data:www-data db/   # adjust user to your web server user
   ```

5. Visit `https://yourdomain.com/uno/` — the database initializes automatically on first load.

---

## Nginx Config Snippet

```nginx
server {
    listen 80;
    server_name yourdomain.com;
    root /var/www/html;

    location /uno/ {
        try_files $uri $uri/ /uno/index.php?$query_string;

        location ~ \.php$ {
            fastcgi_pass unix:/run/php/php8.1-fpm.sock;
            fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
            include fastcgi_params;
        }
    }
}
```

---

## Apache `.htaccess`

Place in the `uno/` directory:

```apache
Options -Indexes
RewriteEngine On
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^ index.php [QSA,L]

# Deny direct access to db/
<FilesMatch "\.sqlite$">
    Order allow,deny
    Deny from all
</FilesMatch>
```

---

## Reset All Data

```bash
php db/reset.php
```

This wipes all rooms, players, hands, game states, and logs.

---

## UNO Rules Implemented

| Rule | Status |
|---|---|
| Standard 108-card deck | ✅ |
| 7-card deal | ✅ |
| Special starting card handling | ✅ |
| Valid play (color/number/type match) | ✅ |
| Skip, Reverse, Draw Two effects | ✅ |
| Wild color choice | ✅ |
| Wild Draw Four restriction | ✅ |
| Wild Draw Four challenge | ✅ |
| UNO declaration + Catch UNO | ✅ |
| Draw pile reshuffle | ✅ |
| Round scoring (0–9, 20, 50 pts) | ✅ |
| AFK auto-advance (60s timeout) | ✅ |
| House Rule: Stack Draw Two | ✅ |
| House Rule: Jump-In | ✅ |
| House Rule: Seven-Zero | ✅ |

---

## File Structure

```
uno/
├── index.php           Landing page (create or join room)
├── lobby.php           Waiting room with live player list
├── game.php            Main game view (per-player, session-isolated)
├── api.php             All AJAX/JSON endpoints
├── config.php          Configuration (BASE_URL, DB settings)
├── engine/
│   ├── Card.php        Card value object
│   ├── Deck.php        Deck builder and serializer
│   ├── Player.php      Player model
│   ├── Rules.php       Pure rule validation functions
│   └── Game.php        Core game state machine
├── db/
│   ├── schema.sql      Full DB schema
│   ├── Database.php    PDO singleton wrapper
│   ├── init.php        Database initialization script
│   └── reset.php       Wipe all data script
├── css/
│   └── style.css       All styles (CSS-drawn cards, responsive layout)
└── README.md
```

---

## Security Notes

- All game logic is server-side only.
- PDO prepared statements throughout — no SQL injection surface.
- Session IDs are regenerated on login.
- `session.cookie_httponly` and `session.cookie_samesite=Strict` enforced in `config.php`.
- No other player's hand is ever included in API responses.
- `turn_token` nonce prevents double-submission.
- State polling is rate-limited to 2 requests/second per session.
