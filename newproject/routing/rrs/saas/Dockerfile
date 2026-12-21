FROM node:22-alpine AS web
WORKDIR /src
ARG VITE_REGISTRATION_ENABLED=false
ARG VITE_REGISTRATION_MODE=
ARG VITE_DEPLOYMENT_ENV=local
ENV VITE_REGISTRATION_ENABLED=${VITE_REGISTRATION_ENABLED} \
    VITE_REGISTRATION_MODE=${VITE_REGISTRATION_MODE} \
    VITE_DEPLOYMENT_ENV=${VITE_DEPLOYMENT_ENV}
COPY web/package*.json ./
RUN npm ci
COPY web/ ./
RUN npm run build

FROM golang:1.25-alpine AS api
WORKDIR /src
COPY go.mod go.sum ./
RUN go mod download
COPY cmd ./cmd
COPY internal ./internal
COPY migrations ./migrations
RUN CGO_ENABLED=0 go build -trimpath -o /control ./cmd/control

FROM alpine:3.22
RUN apk add --no-cache ca-certificates && adduser -D -u 10001 app
WORKDIR /app
COPY --from=api /control /app/control
COPY --from=web /src/dist /app/web
COPY migrations /app/migrations
USER app
EXPOSE 8090
CMD ["/app/control"]
