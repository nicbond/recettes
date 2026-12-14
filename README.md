# Recipes

Symfony 7 application for managing cooking recipes.

This personal project was created to experiment with modern Symfony best practices and explore architectural patterns used in professional projects.

## Features

- Recipe management (CRUD, online/offline status, tags, ingredients, quantities)
- Category and tag management
- Ingredient creation on-the-fly via Tom Select autocomplete
- Recipe image upload, preview and WebP conversion
- Turbo-powered modal forms (edit without page reload)
- Pagination and sortable listings
- Email and SMS notifications
- Responsive administration back-office
- Business rules enforced at application level (e.g. protected deletions)
- Async PDF generation via Symfony Messenger
- Authentication (login, registration) with role-based access control
- Email verification on registration via signed URL (`symfonycasts/verify-email-bundle`)
- Password reset via secure token with expiration (`symfonycasts/reset-password-bundle`)
- Consumer email change with current password verification and confirmation via signed URL
- Secure email change requests with token hashing, expiration and pending email address validation
- Security notifications sent to the current email address when an email change is requested
- Asynchronous email delivery via Symfony Messenger (contact, account verification, password reset, email change confirmation and security notifications)
- Password visibility toggle on all password fields
- Google Authenticator two-factor authentication (2FA) via `scheb/2fa-bundle`
- Granular permissions with PHP enums, Symfony Security Voters, and administrator permission management

> See [TECHNICAL.md](TECHNICAL.md) for a detailed description of the architecture and implementation choices.

## Tech Stack

- PHP 8.4
- Symfony 7
- Doctrine ORM
- MySQL
- Docker / Docker Compose
- Twig
- Symfony UX Autocomplete
- Symfony UX Turbo & Stimulus
- SortableJS
- Bootstrap 5
- Font Awesome
- `symfonycasts/verify-email-bundle`
- `symfonycasts/reset-password-bundle`
- `scheb/2fa-bundle` + `scheb/2fa-google-authenticator`
- Custom Security Voters & PHP Enums for granular permissions
- Symfony Messenger for asynchronous processing
- PHPUnit
- PHPStan
- PHP-CS-Fixer
- Twig CS Fixer
- GrumPHP
- Mailpit

## Requirements

- Docker
- Docker Compose
- Make

## Installation

1. **Rename the project:** Replace all occurrences of `symfony_docker` with your project name across the codebase.
2. **Configure the port:** Open `.env` and update the `PROJECT_PORT` variable to avoid port conflicts.
3. **Create your local environment file:**

   ```bash
   make .env.local
   ```

   *Open `.env.local` afterward to customize your local secrets and overrides.*

4. **Build and start the project:**

   ```bash
   make install
   ```

   > **Note:** Use `make reset` if you need to wipe the database/containers and start fresh.

## Environment variables

```dotenv
# Application URL (used for signed URLs in emails)
DEFAULT_URI=http://localhost:8088

# Frontend URL (used to generate frontend email verification links)
FRONT_URL=http://localhost:8089

# Messenger transport configuration
MESSENGER_TRANSPORT_DSN=doctrine://default
```

## Useful commands

### Find a free port on your machine

```bash
python3 -c "import socket; s=socket.socket(); s.bind(('',0)); print(s.getsockname()[1]); s.close()"
```

### Compile assets

```bash
php bin/console asset-map:compile
```

### Database migrations

```bash
php bin/console make:migration
php bin/console doctrine:migrations:migrate
```

### Load fixtures

```bash
php bin/console doctrine:fixtures:load
```

### Run Messenger workers

Consume all configured asynchronous transports:

```bash
php bin/console messenger:consume async async-contact async-pdf async-user-account-verify async-user-reset-password async-user-email-change
```

Consume only email change messages:

```bash
php bin/console messenger:consume async-user-email-change
```

Failed messages can be inspected and retried using the corresponding failure transports.

## Testing

```bash
php bin/phpunit
php bin/phpunit tests/Controller/Admin/CategoryControllerTest.php
php bin/phpunit --filter testIndex
php bin/phpunit --testdox
```

### Setup the test database

```bash
php bin/console doctrine:database:create --env=test
php bin/console doctrine:migrations:migrate --env=test -n
php bin/console doctrine:fixtures:load --env=test -n
```

### Grant privileges to the test database (if needed)

```bash
docker exec -it <mysql_container_name> mysql -u root -proot -e "GRANT ALL PRIVILEGES ON recettes_test.* TO 'dev'@'%'; FLUSH PRIVILEGES;"
```

## Code Quality

```bash
vendor/bin/phpstan analyse src --level=9
vendor/bin/php-cs-fixer fix
vendor/bin/twig-cs-fixer lint templates/
vendor/bin/twig-cs-fixer fix templates/
vendor/bin/grumphp run
```

## Sending emails

Mailpit captures outgoing emails locally without sending them to real recipients.

- SMTP: `localhost:1025`
- Web interface: [http://localhost:8025/](http://localhost:8025/)

### Manual installation (macOS)

```bash
curl -LO https://github.com/axllent/mailpit/releases/latest/download/mailpit-darwin-arm64.tar.gz
tar -xvzf mailpit-darwin-arm64.tar.gz
chmod +x mailpit
```

## Docker

The development environment includes:

- PHP 8.4 / PHP-FPM
- Apache
- MySQL
- phpMyAdmin
- Mailpit