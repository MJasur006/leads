FROM node:22-alpine
WORKDIR /app
COPY freedom-lead-server.mjs ./
USER node
ENV PORT=3000
EXPOSE 3000
CMD ["node", "freedom-lead-server.mjs"]
