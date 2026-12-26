#!/usr/bin/env bash

# Security advisories cover all of Drupal 10, dev branch included, so Composer
# would otherwise refuse it and move up to Drupal 11.
export COMPOSER_NO_SECURITY_BLOCKING=1
composer -n require --dev drupal/core-recommended:10.6.x-dev --no-update
composer -n update --prefer-lowest
