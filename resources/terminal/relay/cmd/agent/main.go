package main

import (
	"context"
	"flag"
	"fmt"
	"net"
	"net/http"
	"os"
	"os/signal"
	"syscall"
	"time"

	"duplikat/relay/internal/agent"
)

func main() {
	listen := flag.String("listen", "127.0.0.1:8091", "loopback HTTP address for the local EA")
	upstream := flag.String("upstream", "", "fixed HTTPS origin of the Duplikat streaming gateway")
	allowLocal := flag.Bool("allow-local-http", false, "allow an HTTP upstream only on loopback for development")
	flag.Parse()
	host, _, err := net.SplitHostPort(*listen)
	if err != nil || host != "127.0.0.1" {
		fmt.Fprintln(os.Stderr, "agent must bind 127.0.0.1 with an explicit port")
		os.Exit(1)
	}
	handler, err := agent.New(agent.Config{Upstream: *upstream, AllowLocalHTTP: *allowLocal})
	if err != nil {
		fmt.Fprintln(os.Stderr, "invalid agent configuration:", err)
		os.Exit(1)
	}
	defer handler.Close()
	server := &http.Server{Addr: *listen, Handler: handler, ReadHeaderTimeout: 2 * time.Second, ReadTimeout: 3 * time.Second, WriteTimeout: 2 * time.Second, IdleTimeout: 30 * time.Second, MaxHeaderBytes: 8192}
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()
	go func() {
		<-ctx.Done()
		shutdown, cancel := context.WithTimeout(context.Background(), 3*time.Second)
		defer cancel()
		_ = server.Shutdown(shutdown)
	}()
	fmt.Fprintln(os.Stdout, "Duplikat local agent ready on", *listen, "(credentials remain in memory)")
	if err := server.ListenAndServe(); err != nil && err != http.ErrServerClosed {
		fmt.Fprintln(os.Stderr, "agent listener failed")
		os.Exit(1)
	}
}
