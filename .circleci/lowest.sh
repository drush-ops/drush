#!/usr/bin/env bash

# Pin the Drupal 10 dev branch. Composer refuses releases that have security
# advisories, and would otherwise move up to Drupal 11 when all of Drupal 10
# is affected.
composer -n require --dev drupal/core-recommended:10.6.x-dev --no-update
composer -n update --prefer-lowest
