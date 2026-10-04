#!/bin/sh
set -e

# Troca os ${VARIAVEL} do definitions.json pelos valores do ambiente (vindos do .env)
perl -pe '
  s/\$\{(\w+)\}/
    defined $ENV{$1} or die "Variavel $1 nao definida no .env\n";
    (my $v = $ENV{$1}) =~ s{(["\\])}{\\$1}g; $v
  /ge
' /etc/rabbitmq/definitions.json > /tmp/definitions.json

exec docker-entrypoint.sh "$@"
