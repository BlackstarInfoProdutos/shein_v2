FROM php:8.2-apache

# .htaccess precisa de mod_rewrite (HTTPS force) e mod_headers; AllowOverride
# All pra Apache ler os .htaccess (protecao de .private/.git, redirects).
RUN a2enmod rewrite headers \
    && sed -ri -e 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf

# Document root do php:apache e /var/www/html
COPY . /var/www/html/
