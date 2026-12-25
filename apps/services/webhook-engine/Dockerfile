FROM golang:1.27.4-alpine AS builder

WORKDIR /src
COPY go.mod ./
RUN go mod download

COPY . .
RUN CGO_ENABLED=0 GOOS=linux go build -o /out/webhook-engine ./cmd/server

FROM alpine:3.21
RUN apk add --no-cache ca-certificates wget \
    && adduser -D -H -u 10001 payflow \
    && mkdir -p /var/lib/payflow/webhook \
    && chown -R payflow:payflow /var/lib/payflow
WORKDIR /app
COPY --from=builder /out/webhook-engine /app/webhook-engine
USER payflow

ENV PORT=8082
EXPOSE 8082

ENTRYPOINT ["/app/webhook-engine"]
