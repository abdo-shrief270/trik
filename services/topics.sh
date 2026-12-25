#!/bin/sh
# Makes the topics of the receiving path, or sets an existing one right (ADR 0017). Runs in the Redpanda image, and again
# whenever it changes:   docker compose exec -T redpanda sh -s < services/topics.sh
# Redpanda never makes a topic by itself here: a wrong default would lose or refuse deliveries.
#
#   write.caching=false        an answer means "on disk". Redpanda's dev mode turns this off and answers from memory
#   max.message.bytes          deliveries.MaxRecord: one number's part of Meta's largest body
#   retention.ms               how long the writer or the database may be away. The records are customers' messages, and
#                              an erased customer can't be taken out of a topic: not longer than needed
#   segment.ms                 only a closed file is deleted. Without it a quiet topic keeps its file open, and every record in it,
#                              for two weeks more
#   partitions                 how many writers can share a lane. MORE PARTITIONS LATER MOVE NUMBERS TO OTHER PARTITIONS:
#                              see "Order" in the ADR first
set -eu
partitions=${PARTITIONS:-12}
day=86400000
hour=3600000
make() { # name, partitions, days, hours until a file is closed
  if ! rpk topic describe "$1" > /dev/null 2>&1; then rpk topic create "$1" -p "$2" -r "${REPLICAS:-1}"; fi
  rpk topic alter-config "$1" --set write.caching=false --set max.message.bytes=8388608 --set "retention.ms=$(($3 * day))" --set "segment.ms=$(($4 * hour))"
}
for topic in trik.whatsapp.deliveries trik.whatsapp.statuses; do
  make "$topic" "$partitions" 3 6
  make "$topic.dead" 1 14 24
done
# The sending path. A record is worth nothing once its lease is over (5 minutes), and Laravel plans its sends again: an hour.
make trik.whatsapp.sends "$partitions" 1 1
make trik.whatsapp.sends.dead 1 14 24
rpk topic alter-config trik.whatsapp.sends --set retention.ms=3600000
