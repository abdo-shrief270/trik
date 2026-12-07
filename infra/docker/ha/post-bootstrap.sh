#!/bin/sh
# Run once by Patroni after it creates the cluster ($1: a connection string as the superuser). Local/CI only: the
# test role and databases (production keeps its roles from infra/postgres/roles.sql).
set -eu
psql "$1" -v ON_ERROR_STOP=1 \
  -c "create role trik login superuser password 'trik'" \
  -c "create database trik_test owner trik" \
  -c "create database trik_test_shard2 owner trik"
