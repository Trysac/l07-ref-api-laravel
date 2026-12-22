# MySQL for the compose stack (wave 3, ADR 0012): the official image with two things removed that
# the server never runs and that carry every High/Critical Trivy finding of the official image:
# MySQL Shell (its bundled Python: certifi, cryptography, pyOpenSSL, urllib3) and gosu (built with
# Go 1.24.6). The container runs as `mysql` (uid 999) from the start, so the entrypoint never
# needs gosu to drop root. compose.yaml keeps its own (authenticated) health check.
FROM mysql:8.4.13.1@sha256:40cbe63f35f4ebcf8261d4bf3eceabce8a7d0043fef38b36315206a0c91a60ea
RUN microdnf remove -y mysql-shell && microdnf clean all && rm -f /usr/local/bin/gosu
USER mysql
HEALTHCHECK --interval=3s --timeout=3s --retries=60 --start-period=20s CMD ["mysqladmin", "ping", "-h", "127.0.0.1", "--silent"]
