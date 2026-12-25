FROM golang:alpine AS builder

WORKDIR /src
COPY go.mod ./
RUN go mod download

COPY . .
RUN CGO_ENABLED=0 GOOS=linux go build -o /out/webhook-engine ./cmd/server

FROM alpine:3.21
RUN apk add --no-cache ca-certificates
WORKDIR /app
COPY --from=builder /out/webhook-engine /app/webhook-engine

ENV PORT=8082
EXPOSE 8082

ENTRYPOINT ["/app/webhook-engine"]
