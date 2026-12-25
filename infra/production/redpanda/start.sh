#!/bin/sh
# Starts Redpanda for the Go services (ADR 0017): one node, production mode (an answer means "on disk"), every client with a
# name and a password. It runs as the container's entrypoint; setup.sh then makes the users, their rights and the topics.
# The passwords come from a file only this container and setup read, never from a command line or `docker inspect`.
set -eu
. /run/trik/passwords.env
umask 077
cat > /etc/redpanda/redpanda.yaml << YAML
redpanda:
  data_directory: /var/lib/redpanda/data
  developer_mode: false
  empty_seed_starts_cluster: true
  seed_servers: []
  rpc_server: { address: 0.0.0.0, port: 33145 }
  advertised_rpc_api: { address: redpanda, port: 33145 }
  kafka_api:
    - { name: internal, address: 0.0.0.0, port: 9092, authentication_method: sasl }
  advertised_kafka_api:
    - { name: internal, address: redpanda, port: 9092 }
  admin:
    - { address: 0.0.0.0, port: 9644 }
pandaproxy:
  pandaproxy_api:
    - { name: internal, address: 0.0.0.0, port: 8082, authentication_method: http_basic }
  advertised_pandaproxy_api:
    - { name: internal, address: redpanda, port: 8082 }
pandaproxy_client:
  brokers:
    - { address: 127.0.0.1, port: 9092 }
rpk:
  overprovisioned: true
YAML
# read once, when the cluster is made; setup.sh sets the same again at every start
cat > /etc/redpanda/.bootstrap.yaml << YAML
admin_api_require_auth: true
kafka_enable_authorization: true
superusers: [admin]
auto_create_topics_enabled: false
write_caching_default: "false"
enable_metrics_reporter: false
YAML
export RP_BOOTSTRAP_USER="admin:$REDPANDA_ADMIN_PASSWORD:SCRAM-SHA-512"
exec rpk redpanda start --check=false --overprovisioned --smp "${REDPANDA_SMP:-1}" --memory "${REDPANDA_RAM:-1G}" --reserve-memory 0M
