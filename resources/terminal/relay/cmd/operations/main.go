package main

import (
	"context"
	"duplikat/relay/internal/operations"
	"flag"
	"fmt"
	"net/http"
	"os"
	"time"
)

func main() {
	if err := run(os.Args[1:]); err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
}
func run(args []string) error {
	if len(args) == 0 {
		return fmt.Errorf("operations_command_required")
	}
	flags := flag.NewFlagSet(args[0], flag.ContinueOnError)
	switch args[0] {
	case "run-backup":
		directory := flags.String("project-dir", "/opt/duplikat", "production checkout directory")
		state := flags.String("state", "/var/lib/duplikat-operations/backup.json", "sanitized operations state")
		localOnly := flags.Bool("local-only", false, "explicitly skip offsite upload, never counts as complete offsite backup")
		if err := flags.Parse(args[1:]); err != nil {
			return err
		}
		ctx, cancel := context.WithTimeout(context.Background(), time.Hour)
		defer cancel()
		return (operations.RunConfig{ProjectDir: *directory, StatePath: *state, LocalOnly: *localOnly}).Run(ctx)
	case "push-backup":
		artifact := flags.String("artifact", "", "encrypted artifact basename")
		if err := flags.Parse(args[1:]); err != nil {
			return err
		}
		access, err := operations.ReadSecret(os.Getenv("OFFSITE_ACCESS_KEY_FILE"))
		if err != nil {
			return err
		}
		secret, err := operations.ReadSecret(os.Getenv("OFFSITE_SECRET_KEY_FILE"))
		if err != nil {
			return err
		}
		ctx, cancel := context.WithTimeout(context.Background(), time.Hour)
		defer cancel()
		digest, err := (operations.S3Config{Endpoint: os.Getenv("OFFSITE_ENDPOINT"), Region: os.Getenv("OFFSITE_REGION"), Bucket: os.Getenv("OFFSITE_BUCKET"), Prefix: os.Getenv("OFFSITE_PREFIX"), AccessKey: access, SecretKey: secret, ConditionalWrites: os.Getenv("OFFSITE_CONDITIONAL_WRITES") == "true"}).Upload(ctx, "/var/backups/duplikat", *artifact)
		if err == nil {
			fmt.Printf("{\"status\":\"verified\",\"offsite\":true,\"sha256\":%q}\n", digest)
		}
		return err
	case "serve-metrics":
		address := flags.String("listen", ":9116", "private metrics address")
		state := flags.String("state", "/state/backup.json", "sanitized state path")
		if err := flags.Parse(args[1:]); err != nil {
			return err
		}
		return (&http.Server{Addr: *address, Handler: operations.MetricsHandler(*state), ReadHeaderTimeout: 2 * time.Second, ReadTimeout: 3 * time.Second, WriteTimeout: 5 * time.Second, IdleTimeout: 30 * time.Second, MaxHeaderBytes: 8192}).ListenAndServe()
	default:
		return fmt.Errorf("unknown_operations_command")
	}
}
