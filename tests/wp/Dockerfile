# The throwaway WordPress the tests run in: the official image, with WP-CLI, pngquant and room for real photos. The
# same things Offprint's image has.
ARG BURNISH_WP_TAG=7.2-php8.3-apache
FROM wordpress:${BURNISH_WP_TAG}
ARG WP_CLI_VERSION=2.11.0
ADD --checksum=sha256:a39021ac809530ea607580dbf93afbc46ba02f86b6cffd03de4b126ca53079f6 \
    https://github.com/wp-cli/wp-cli/releases/download/v${WP_CLI_VERSION}/wp-cli-${WP_CLI_VERSION}.phar /usr/local/bin/wp
RUN chmod 755 /usr/local/bin/wp \
 && apt-get update && apt-get install -y --no-install-recommends pngquant \
 && rm -rf /var/lib/apt/lists/* \
 && printf 'upload_max_filesize = 64M\npost_max_size = 72M\n' > /usr/local/etc/php/conf.d/burnish-uploads.ini
