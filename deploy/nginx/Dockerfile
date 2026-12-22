# nginx for the FPM bench target (wave 3, ADR 0012): the official image with the Alpine package
# fixes already published (busybox 1.37.0-r35 and others) applied on top, running as `nginx`
# (it listens on 8080, so no root is needed; pid file moved to /tmp).
FROM nginx:1.30.9-alpine@sha256:83cc137be6094da4a311e2882a048eb15d463ff06250f4c05dd611d27468bdce
RUN apk upgrade --no-cache \
 && sed -i -e '/^user /d' -e 's,^pid .*,pid /tmp/nginx.pid;,' /etc/nginx/nginx.conf \
 && chown -R nginx:nginx /var/cache/nginx
USER nginx
HEALTHCHECK --interval=5s --timeout=3s --retries=20 CMD ["wget", "-q", "-O", "/dev/null", "http://127.0.0.1:8080/nginx-health"]
