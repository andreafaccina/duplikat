FROM mysql:8.4@sha256:32e5836cf9530d670b55a27114f647c7d6bca27efacb87b47f83b41e7362c378
RUN microdnf install -y gnupg2 tar gzip findutils coreutils && microdnf clean all
COPY infra/backup /opt/duplikat-backup
RUN chmod 755 /opt/duplikat-backup/*.sh && mkdir -p /var/backups/duplikat && chown mysql:mysql /var/backups/duplikat
USER mysql
ENTRYPOINT []
CMD ["/opt/duplikat-backup/backup.sh"]
