# 形态A：RRS(RequestRoutingService-go) 反爬网关 · 多阶段构建
# 服务器无 Go，用 golang 镜像构建；纯标准库，无外部依赖。
FROM golang:1.27-alpine AS build
WORKDIR /src
COPY go.mod ./
COPY cmd ./cmd
COPY internal ./internal
COPY web ./web
COPY config.json ./config.json
RUN CGO_ENABLED=0 GOOS=linux go build -trimpath -o /out/rrs-server ./cmd/server

FROM alpine:3.20
RUN apk add --no-cache ca-certificates && adduser -D -H -u 10001 appuser
COPY --from=build /out/rrs-server /usr/local/bin/rrs-server
COPY --from=build /src/config.json /app/config.json
# L0 网络层数据（facebook/blacklist/tor/datacenter/vpn/GeoIP）；config 里 network.enabled=true 启动时必须可读
COPY data/l0 /app/data/l0
# 上传的原 config 可能是 600 root，运行用户 appuser 读不了；显式授权数据与配置
RUN mkdir -p /app/state && chown -R appuser:appuser /app/data /app/state && chown appuser:appuser /app/config.json
WORKDIR /app
USER appuser
EXPOSE 8081
# 数据更新：镜像内为构建时快照；如需持续更新，挂载卷覆盖 /app/data/l0
#   docker run -v /host/l0:/app/data/l0:ro ...  （宿主机用 node scripts/update-l0.js 生成）
CMD ["/usr/local/bin/rrs-server", "-config", "/app/config.json", "-runtime", "/app/state/runtime.json"]
