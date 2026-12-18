# Solr image for the integration tests of the 4.6 line, published as
# ghcr.io/se7enxweb/core/solr by .github/workflows/gha-docker-solr.yaml.
# The configuration set comes from ibexa/solr 4.6, the bundle these tests run against.
FROM alpine:3.18.5 as builder
RUN apk add --no-cache --upgrade bash git curl
RUN adduser --disabled-password user
USER user
WORKDIR /home/user
RUN git clone --depth=1 --branch=4.6 https://github.com/ibexa/solr.git solr
RUN ./solr/bin/generate-solr-config.sh --destination-dir=config --solr-version=8.6.3

FROM solr:8.6.3
LABEL org.opencontainers.image.source="https://github.com/se7enxweb/core"
LABEL org.opencontainers.image.description="Solr 8.6.3 with the ibexa/solr 4.6 configuration set, for the Solr integration tests of se7enxweb/core"
USER root
RUN rm -rf server/solr/configsets/_default/conf/*
USER solr
COPY --from=builder /home/user/config server/solr/configsets/_default/conf
CMD ["solr-precreate", "collection1"]
