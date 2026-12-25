#!/bin/sh
# Makes Redpanda right for the Go services: settings, users, what each may do, and the topics. Runs in a container of its
# own before the services start, at every `docker compose up`; running it again changes only what isn't right.
#
#   intake      writes trik.whatsapp.deliveries and .statuses, reads nothing
#   writer      reads those two in its own groups, writes their .dead
#   dispatcher  reads trik.whatsapp.sends in its own group, writes its .dead
#   api         writes trik.whatsapp.sends (through the HTTP proxy), reads nothing
#
# A password is changed in the vault, then Ansible, then `docker compose up -d`. The admin's own: docs/runbooks/go-services.md.
set -eu
. /run/trik/passwords.env
admin=http://redpanda:9644
export RPK_BROKERS=redpanda:9092 RPK_ADMIN_HOSTS=redpanda:9644 RPK_USER=admin RPK_PASS="$REDPANDA_ADMIN_PASSWORD" RPK_SASL_MECHANISM=SCRAM-SHA-512

# the admin API, its password and the body on stdin: neither is ever an argument that `ps` shows
call() { # method, path, body
  printf 'user = "admin:%s"\nrequest = "%s"\nheader = "Content-Type: application/json"\ndata = "%s"\n' \
    "$REDPANDA_ADMIN_PASSWORD" "$1" "$(printf %s "$3" | sed 's/"/\\"/g')" | curl -K - -s -o /dev/null -w '%{http_code}' "$admin$2"
}
user() { # name, password
  body="{\"username\":\"$1\",\"password\":\"$2\",\"algorithm\":\"SCRAM-SHA-512\"}"
  code=$(call POST /v1/security/users "$body")
  # there already: the password of the vault, whatever it was
  [ "$code" = 200 ] || code=$(call PUT "/v1/security/users/$1" "$body")
  [ "$code" = 200 ] || { echo "user $1: the admin API answered $code" >&2; exit 1; }
}

# the two balancing settings are Redpanda's paid features, on by default for a trial of 30 days: one node has nothing to balance
for setting in kafka_enable_authorization=true auto_create_topics_enabled=false write_caching_default=false enable_metrics_reporter=false \
  partition_autobalancing_mode=node_add core_balancing_continuous=false \
  "storage_min_free_bytes=${REDPANDA_MIN_FREE_BYTES:-21474836480}"; do
  rpk cluster config set "${setting%%=*}" "${setting#*=}" > /dev/null
done
rpk cluster config set superusers '["admin"]' > /dev/null

user intake "$REDPANDA_INTAKE_PASSWORD"
user writer "$REDPANDA_WRITER_PASSWORD"
user dispatcher "$REDPANDA_DISPATCHER_PASSWORD"
user api "$REDPANDA_API_PASSWORD"

sh /trik/topics.sh > /dev/null

deliveries=trik.whatsapp.deliveries statuses=trik.whatsapp.statuses sends=trik.whatsapp.sends
allow() { who=$1; shift; rpk security acl create --allow-principal "User:$who" "$@" > /dev/null; }
allow intake --operation write,describe --topic "$deliveries,$statuses"
allow writer --operation read,describe --topic "$deliveries,$statuses"
allow writer --operation write,describe --topic "$deliveries.dead,$statuses.dead"
allow writer --operation read,describe --group message-writer --resource-pattern-type prefixed
allow dispatcher --operation read,describe --topic "$sends"
allow dispatcher --operation write,describe --topic "$sends.dead"
allow dispatcher --operation read,describe --group trik-dispatcher
allow api --operation write,describe --topic "$sends"
# `make-room`: keep what is stored already for minutes instead of days, until setup runs again (go-services.sh make-room)
if [ "${1:-}" = make-room ]; then
  rpk topic alter-config "$deliveries" "$statuses" --set retention.ms=600000 --set segment.ms=600000 > /dev/null
  echo "Redpanda deletes what is older than 10 to 20 minutes now"
  exit
fi
echo "Redpanda is ready: $(rpk topic list | tail -n +2 | wc -l) topics, 4 users"
