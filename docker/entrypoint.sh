#!/bin/sh
set -eu
# Render supplies PORT. Apache runs in foreground; worker is a supervised side process.
: "${PORT:=10000}"
sed -ri "s/Listen 80/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri "s/:80>/:${PORT}>/" /etc/apache2/sites-available/000-default.conf
mkdir -p /var/lib/php/sessions /var/lib/botrocket/services /var/lib/botrocket/venvs /var/lib/botrocket/cache /var/cache/pip-botrocket
chmod 755 /var/lib/botrocket /var/lib/botrocket/services /var/lib/botrocket/venvs
chown www-data:www-data /var/lib/php/sessions
chown -R www-data:www-data /var/lib/botrocket/cache
chown -R botrunner:botrunner /var/lib/botrocket/services /var/lib/botrocket/venvs /var/cache/pip-botrocket
# Keep the website process independent from worker crashes. The worker is restarted if it exits.
(
  while :; do
    php /var/www/html/worker.php >> /var/log/botrocket-worker.log 2>&1
    echo "[$(date -Iseconds)] Worker exited; restarting in 3 seconds." >> /var/log/botrocket-worker.log
    sleep 3
  done
) &
exec apache2-foreground
