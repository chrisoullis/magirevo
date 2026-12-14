
Enabled here and verified. Optional tracking still requires consent through **Analytics preferences** in the footer. Public counters and automatic purging remain OFF.

To enable in production:

1. Deploy the code and run additive migrations:
   ```sh
   php artisan migrate --force
   ```

2. Set these production environment variables:
   ```dotenv
   ANALYTICS_ENABLED=true
   ANALYTICS_SHARE_ENABLED=true
   ANALYTICS_PRODUCT_ENABLED=true
   ANALYTICS_PUBLIC_SHARE_COUNT_ENABLED=false
   ANALYTICS_RETENTION_ENABLED=false
   ```

3. Refresh configuration and restart queue workers:
   ```sh
   php artisan config:cache
   php artisan queue:restart
   ```

4. Verify with:
   ```sh
   php artisan config:show analytics
   ```

Admins need `analytics.view` and `analytics.export` permissions. Enable retention separately once your retention policy and Laravel scheduler are configured.
