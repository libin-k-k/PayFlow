FROM golang:1.27.4-alpine AS builder

WORKDIR /src
COPY go.mod ./
RUN go mod download

COPY . .
RUN CGO_ENABLED=0 GOOS=linux go build -o /out/payment-orchestrator ./cmd/server

FROM alpine:3.21
RUN apk add --no-cache ca-certificates wget \
    && adduser -D -H -u 10001 payflow
WORKDIR /app
COPY --from=builder /out/payment-orchestrator /app/payment-orchestrator
USER payflow

ENV PORT=8081
EXPOSE 8081

ENTRYPOINT ["/app/payment-orchestrator"]
