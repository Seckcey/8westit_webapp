FROM node:24-alpine AS build
WORKDIR /board
COPY package.json package-lock.json ./
RUN npm ci --ignore-scripts
COPY . .
RUN npm test && npm run build

FROM node:24-alpine
WORKDIR /board
COPY --from=build /board/dist ./dist
COPY preview-server.mjs ./preview-server.mjs
USER node
EXPOSE 4173
CMD ["node", "preview-server.mjs"]
