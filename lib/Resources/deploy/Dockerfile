# Builds {{appName}} from its exported source into an installer image.
# The installer copies the built app into the shared apps volume and fetches
# OpenRegister; compose.yaml then starts a stock Nextcloud on that volume.

FROM composer:2 AS php
WORKDIR /app
COPY . .
# An exported app carries no composer.lock. Without one, `composer install`
# resolves require-dev too (phpqa needs ext-xsl, which this image lacks), so
# resolve only the runtime requirements from a copy without require-dev.
RUN if [ -f composer.lock ]; then \
		composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader; \
	else \
		php -r '$c = json_decode(file_get_contents("composer.json"), true); unset($c["require-dev"]); file_put_contents("composer.runtime.json", json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));' \
		&& COMPOSER=composer.runtime.json composer update --no-dev --no-interaction --prefer-dist --optimize-autoloader \
		&& rm -f composer.runtime.json composer.runtime.lock; \
	fi

FROM node:22-alpine AS frontend
WORKDIR /app
COPY --from=php /app .
# `npm ci` needs a package-lock.json, which an exported app does not carry.
RUN if [ -f package-lock.json ]; then npm ci; else npm install --no-audit --no-fund; fi \
	&& npm run build && rm -rf node_modules

FROM alpine:3.20
RUN apk add --no-cache curl tar
COPY --from=frontend /app /app-src/{{appId}}
COPY deploy/install-apps.sh /install-apps.sh
COPY deploy/enable-apps.sh /enable-apps.sh
RUN rm -rf /app-src/{{appId}}/deploy && chmod 0755 /install-apps.sh
CMD ["/bin/sh", "/install-apps.sh"]
