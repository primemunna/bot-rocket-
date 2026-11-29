FROM php:8.2-apache-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends python3 python3-pip python3-venv procps util-linux ca-certificates curl libzip-dev libcurl4-openssl-dev && rm -rf /var/lib/apt/lists/*
RUN python3 -m pip install --no-cache-dir --break-system-packages huggingface_hub cryptography
RUN docker-php-ext-install zip curl
RUN useradd --system --create-home --shell /usr/sbin/nologin botrunner
RUN mkdir -p /var/lib/bothostliy/services /var/lib/bothostliy/venvs /var/lib/bothostliy/cache /var/cache/pip-bothostliy && chown -R www-data:www-data /var/lib/bothostliy && chown -R botrunner:botrunner /var/cache/pip-bothostliy /var/lib/bothostliy/venvs
RUN command -v runuser >/dev/null 2>&1 && test -x /usr/sbin/runuser
RUN a2enmod rewrite headers
WORKDIR /var/www/html
COPY . /var/www/html/
RUN chown -R www-data:www-data /var/www/html && chmod 750 /var/www/html
RUN printf "upload_max_filesize=64M\npost_max_size=64M\nmax_file_uploads=250\nmax_execution_time=120\n" > /usr/local/etc/php/conf.d/bothostliy-uploads.ini
ENV APACHE_DOCUMENT_ROOT=/var/www/html
COPY docker/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh
EXPOSE 10000
CMD ["/entrypoint.sh"]
