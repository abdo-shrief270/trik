# PostgreSQL managed by Patroni (ADR 0015, step 4): automatic failover, synchronous replication, and a read check that
# lets HAProxy send reads only to replicas that can't be stale. Used by the local/CI HA stack (compose.yml); production
# builds the same layers on top of its pgBackRest image (infra/production/postgres).
ARG PG_IMAGE=postgres:19-alpine
FROM ${PG_IMAGE}

ARG PATRONI_SPEC="patroni[etcd3]>=4.0,<5"
RUN apk add --no-cache python3 py3-pip py3-psycopg2 py3-yaml py3-urllib3 \
 && pip install --no-cache-dir --break-system-packages "${PATRONI_SPEC}" \
 && patroni --version \
 && install -d -o postgres -g postgres -m 0700 /var/lib/postgresql/patroni

COPY --chmod=0755 entrypoint.sh readcheck.py post-bootstrap.sh /trik/
COPY patroni.yml /trik/patroni.yml

USER postgres
ENTRYPOINT ["/trik/entrypoint.sh"]
