ARG PHP_IMAGE
FROM node:22-bookworm-slim AS gateway
WORKDIR /opt/ablaki-realtime
COPY package.json package-lock.json ./
RUN npm ci --omit=dev --ignore-scripts --no-audit --no-fund
COPY world-socket.mjs check-chronicle.mjs ./

FROM ${PHP_IMAGE}
COPY --from=gateway /usr/local/bin/node /usr/local/bin/node
COPY --from=gateway /opt/ablaki-realtime /opt/ablaki-realtime
WORKDIR /opt/ablaki-realtime
USER www-data
ENTRYPOINT ["/usr/local/bin/node", "world-socket.mjs"]
CMD []
