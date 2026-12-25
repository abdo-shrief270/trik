# One image per service: docker build --build-arg SERVICE=webhook-intake services
FROM golang:1.27 AS build
WORKDIR /src
COPY go.mod go.sum ./
RUN go mod download
COPY . .
# all of them, in a layer that is the same for each: the second image only takes its own program
RUN CGO_ENABLED=0 go build -trimpath -ldflags="-s -w" -o /services/ ./...

# no shell, no package manager, not root
FROM gcr.io/distroless/static-debian12:nonroot
ARG SERVICE
COPY --from=build /services/${SERVICE} /service
ENTRYPOINT ["/service"]
