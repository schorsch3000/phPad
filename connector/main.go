// phpad-mcp connects AI agents to a phPad server over MCP (stdio): they list, search, read and edit pads
// as Markdown, while people edit the same pads live in the browser. See docs/mcp.md.
//
// Configuration (environment):
//
//	PHPAD_URL       the server, e.g. https://pad.example.com
//	PHPAD_PASSWORD  a user or admin password; without one, only what the server allows everyone
package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"log"
	"os"
	"os/signal"
	"syscall"
	"time"

	"github.com/modelcontextprotocol/go-sdk/mcp"
	"github.com/schorsch3000/phpad/connector/internal/pads"
	"github.com/schorsch3000/phpad/connector/internal/phpad"
	"github.com/schorsch3000/phpad/connector/internal/ydoc"
)

// version is set at build time (-ldflags "-X main.version=…").
var version = "dev"

func main() {
	showVersion := flag.Bool("version", false, "print the version and exit")
	flag.Parse()
	if *showVersion {
		fmt.Println(version)
		return
	}
	// stdout carries the MCP messages: everything else goes to stderr
	log.SetOutput(os.Stderr)
	log.SetPrefix("phpad-mcp: ")
	log.SetFlags(0)

	baseURL := os.Getenv("PHPAD_URL")
	if baseURL == "" {
		log.Fatal("PHPAD_URL is not set (the address of the phPad server, e.g. https://pad.example.com)")
	}
	client, err := phpad.New(baseURL, os.Getenv("PHPAD_PASSWORD"))
	if err != nil {
		log.Fatal(err)
	}
	rt, err := ydoc.New()
	if err != nil {
		log.Fatal(err)
	}

	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()

	// The tools offered follow the session's rights, so an agent is not shown what the server would refuse.
	// If the server cannot be reached now, all are offered and each call reports what goes wrong.
	startCtx, cancel := context.WithTimeout(ctx, 10*time.Second)
	me, err := client.Me(startCtx)
	cancel()
	if errors.Is(err, phpad.ErrWrongPassword) {
		log.Fatal(err)
	}
	if err != nil {
		log.Printf("cannot reach %s yet (%v); offering all tools", baseURL, err)
		me = nil
	}

	server := mcp.NewServer(&mcp.Implementation{Name: "phpad", Title: "phPad", Version: version}, &mcp.ServerOptions{
		Instructions: instructions,
	})
	t := &tools{client: client, store: pads.NewStore(rt, client)}
	t.register(server, me)
	if err := server.Run(ctx, &mcp.StdioTransport{}); err != nil && ctx.Err() == nil {
		log.Fatal(err)
	}
}

const instructions = `phPad is a server for Markdown documents ("pads") that people edit together live in the browser. You edit the same pads at the same time; your changes are merged with theirs and they see them appear.

- A pad's title is its first "# " heading. Pads are addressed by their id (22 characters) or their link (…/p/<id>/…); both work wherever a tool asks for a pad.
- Prefer edit_pad (replace one exact piece of text) or append_to_pad over write_pad: small edits keep what others type meanwhile and keep the history readable.
- Read a pad again before editing it after a while: people may have changed it.
- Every edit saves a version in the pad's history, so it can be compared and restored.
- search_pads looks at each pad's newest saved version; edits from the last minute or two that nobody saved yet are not found.`
