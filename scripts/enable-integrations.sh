#!/usr/bin/env bash
# Enable installed modules; BC login remains gated by deployment settings.
set -euo pipefail
cd "$(dirname "$0")/.."
vendor/bin/drush en os2web_nemlogin os2web_datalookup os2web_key os2web_audit -y
vendor/bin/drush cr
printf '%s\n' 'Modules enabled. Configure approved test services; live remains disabled on a demo database.'
