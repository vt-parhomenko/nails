# PostgreSQL 19.0 + pgBackRest 2.60.1 з PGDG (арх. 2.2, 14.4).
# Налаштування стензи, archive_command і бекапів — спайк 1.1.S4 і задачі віхи 1.7.
ARG POSTGRES_IMAGE=postgres:19.0-trixie@sha256:4ea94de574c17f0372722806c949757050fbb1cd7648410fe45d6bba275cc00e
FROM ${POSTGRES_IMAGE}

ARG PGBACKREST_VERSION=2.60.1-1.pgdg13+1
RUN apt-get update \
    && apt-get install -y --no-install-recommends "pgbackrest=${PGBACKREST_VERSION}" \
    && rm -rf /var/lib/apt/lists/* \
    && pgbackrest version
