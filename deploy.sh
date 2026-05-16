#!/bin/bash
set -e

echo "======================================="
echo " 🚀 Laravel Deployment Started"
echo "======================================="

cd /var/www/IMM_play_backend
echo "Running as: $(whoami)"
echo "📥 Pulling latest code..."
git fetch --all
git reset --hard origin/main

echo "📦 Installing PHP dependencies..."
composer install --no-dev --optimize-autoloader

echo "🗄️ Running migrations..."
php artisan migrate --force

echo "🧹 Clearing and caching..."
php artisan optimize:clear
php artisan config:cache
php artisan route:cache


echo "======================================="
echo " ✅ Deployment Completed Successfully!"
echo "======================================="
