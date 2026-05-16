🚀 IMM Play Backend (Laravel 11 – API Only)

This project is a Laravel 11 REST API backend.
It powers authentication, user management, and future modules like tournaments, wallets, and rewards.
The project is API-only — no Vue frontend included.

📌 Features Implemented

🔑 Authentication with Laravel Sanctum

User & Super Admin roles

Login, Registration, Logout

Email verification with OTP (test mode)

Password management (Forgot, Reset, Change)

👤 Profile Management

Fetch profile

Update profile (with local avatar upload)

🛡️ Role-based Middleware

UserMiddleware → Protects user-only routes

AdminMiddleware → Protects admin-only routes

⚙️ Setup Script

setup.sh automates project installation & setup

📂 Project Structure
app/
 ├── Http/
 │   ├── Controllers/API/   # API Controllers
 │   ├── Middleware/        # Role-based middlewares
 │
bootstrap/
 └── app.php                # Registers middleware (Laravel 11)
routes/
 ├── api.php                # API routes (User + Admin)
 └── web.php                # Minimal web route (API status check)
database/
 ├── migrations/            # DB schema
 └── seeders/               # Super Admin seeder

⚡ Requirements

PHP 8.2+

Composer

MySQL 8+

Laravel 11

Node.js (optional, only if needed later)

Git

🚀 Setup Instructions

Clone repo:

git clone git@github.com:your-org/imm-play-backend.git
cd imm-play-backend


Run setup script:

sh setup.sh


This will:

Install PHP dependencies

Run migrations & seeders

Clear caches

Build project

🔑 Authentication Flow

Registration → /api/app/register (auto-verified email for now)

Login (User) → /api/app/login

Login (Admin) → /api/admin/login

Verify Email → /api/app/verify-email (OTP check)

Forgot Password → /api/app/forgot-password (returns OTP in test mode)

Reset Password → /api/app/reset-password

Change Password → /api/app/change-password (auth required)

Logout → /api/app/logout or /api/admin/logout

All APIs follow a standardized JSON response format via ApiResponse helper.

🛡️ Role-based Access

auth:sanctum → ensures authentication

UserMiddleware → only users can access /api/app/* protected routes

AdminMiddleware → only Super Admin can access /api/admin/* protected routes

🧪 Testing

Run Laravel tests:

php artisan test

🔮 Next Steps

Resend OTP API

Super Admin user management (CRUD, suspend users)

Postman Collection for APIs

Queue-based notification system

Deployment CI/CD via GitHub Actions

📄 License

Private Project — © 2025 IMM Play
