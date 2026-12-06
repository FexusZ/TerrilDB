#!/bin/sh
# Nom du cookie d'abonnement au temps réel d'après l'adresse publique (TERRILDB_PUBLIC_URL) : le préfixe « __Secure- » exige HTTPS,
# les navigateurs le refusent sur une installation en HTTP. Adresse vide ou schéma inconnu : le nom le plus strict.
set -eu
case "$(printf '%s' "${1:-}" | tr 'A-Z' 'a-z')" in
    http://*) printf 'mercure_access_token\n' ;;
    *) printf '__Secure-mercure_access_token\n' ;;
esac
