#!/bin/sh
# Réchauffe le cache avec l'environnement réel (APP_SECRET, DATABASE_URL…) puis sert l'application.
set -eu
# Hôtes acceptés (SYMFONY_TRUSTED_HOSTS) : dérivés de TERRILDB_ALLOWED_HOSTS, donc du domaine configuré hors dépôt.
SYMFONY_TRUSTED_HOSTS="$(sh /usr/local/bin/terrildb-trusted-hosts "${TERRILDB_ALLOWED_HOSTS:-}")"
export SYMFONY_TRUSTED_HOSTS
# Cookie d'abonnement au temps réel : son nom suit le schéma de l'adresse publique (HTTP ou HTTPS), lu par le hub ET par l'application.
# Une valeur posée à la main (MERCURE_COOKIE_NAME dans l'environnement) l'emporte.
MERCURE_COOKIE_NAME="${MERCURE_COOKIE_NAME:-$(sh /usr/local/bin/terrildb-realtime-cookie "${TERRILDB_PUBLIC_URL:-}")}"
export MERCURE_COOKIE_NAME
php bin/console cache:warmup --no-debug
exec frankenphp run --config /etc/frankenphp/Caddyfile --adapter caddyfile
