# Copy to config.sh, which Git ignores, and fill in the test site.
# shellcheck shell=bash disable=SC2034

SITE_URL=https://test.example.com
SITE_IP=192.0.2.10              # Where the site answers, seen from the account itself
SITE_ROOT=/home/test/public_html
SITE_PHP=/usr/local/bin/php     # Command-line PHP with the extensions of the site
SITE_PHP_LOG=/home/test/logs/php.error.log

# Runs the script that arrives on standard input, as the user of the test site.
remote() {
  ssh test@server.example.com /bin/bash --noprofile --norc
}
