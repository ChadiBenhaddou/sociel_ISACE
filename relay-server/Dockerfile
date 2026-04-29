FROM node:20-alpine

WORKDIR /app

# Install build tools needed by better-sqlite3
RUN apk add --no-cache python3 make g++

COPY package*.json ./
RUN npm ci --omit=dev

COPY . .

# Persist SQLite database across restarts (mount a volume at /app/data)
RUN mkdir -p /app/data

EXPOSE 3000

CMD ["node", "server.js"]
