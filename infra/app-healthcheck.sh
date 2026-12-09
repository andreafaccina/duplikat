#!/bin/sh
set -eu
php -r '$socket=@fsockopen("127.0.0.1",9000); exit($socket ? 0 : 1);'
php artisan runtime:ready --quiet
