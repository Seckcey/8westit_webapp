FROM node:24-bookworm-slim
WORKDIR /board
COPY package.json package-lock.json ./
RUN npm ci --ignore-scripts
COPY . .
RUN npm test && npm run build

USER node
CMD ["npm", "run", "test:server"]
