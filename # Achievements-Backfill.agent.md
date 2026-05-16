# Always dry-run first

php artisan achievements:backfill --dry-run

# Full backfill

php artisan achievements:backfill

# Single module

php artisan achievements:backfill --module=creator
php artisan achievements:backfill --module=league

# Single user (debugging)

php artisan achievements:backfill --user=uuid-here --dry-run

# Smaller chunks if on a large DB / low memory server

php artisan achievements:backfill --chunk=50
