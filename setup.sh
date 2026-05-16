#!/bin/bash

echo "======================================="
echo " 🚀 Project Setup Started"
echo "======================================="

# Exit immediately if a command exits with a non-zero status
set -e

# Step 1: Copy .env if not exists
if [ ! -f ".env" ]; then
    echo "📄 Copying .env.example to .env ..."
    cp .env.example .env
else
    echo "✅ .env already exists, skipping..."
fi

# Step 2: Install PHP dependencies
echo "📦 Installing PHP dependencies..."
composer install

# Step 3: Generate application key
echo "🔑 Generating application key..."
php artisan key:generate

# Step 4: Run migrations
echo "🗄️ Running migrations..."
php artisan migrate --seed

# Step 5: Clear caches
echo "🧹 Clearing caches..."
php artisan config:clear
php artisan route:clear
php artisan cache:clear

echo "======================================="
echo " ✅ Project Setup Completed Successfully!"
echo "======================================="
