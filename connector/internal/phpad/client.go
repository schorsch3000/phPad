// Package phpad talks to a phPad server's JSON API (docs/architecture.md) the way the browser does: a
// login cookie, the CSRF token from /api/me, and a random client id per process.
package phpad

import (
	"bytes"
	"context"
	"crypto/rand"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/http/cookiejar"
	"net/url"
	"strings"
	"sync"
	"time"
)

// ErrWrongPassword: the server refused PHPAD_PASSWORD.
var ErrWrongPassword = errors.New("PHPAD_PASSWORD is wrong")

// Client is one session with a phPad server. Safe for concurrent use.
type Client struct {
	base     *url.URL
	password string
	http     *http.Client
	clientID string

	mu   sync.Mutex
	me   *Me
	csrf string
}

// Me is what /api/me says about the session.
type Me struct {
	Role        string `json:"role"`
	Access      string `json:"access"`
	CanRead     bool   `json:"can_read"`
	CanWrite    bool   `json:"can_write"`
	CanList     bool   `json:"can_list"`
	CanSearch   bool   `json:"can_search"`
	CanSeeTags  bool   `json:"can_see_tags"`
	CanEditTags bool   `json:"can_edit_tags"`
	CSRF        string `json:"csrf"`
}

// Error is an answer other than 2xx.
type Error struct {
	Status  int
	Message string
}

func (e *Error) Error() string {
	return fmt.Sprintf("phPad answered %d: %s", e.Status, e.Message)
}

// IsStatus reports whether err is an Error with that status.
func IsStatus(err error, status int) bool {
	var e *Error
	return errors.As(err, &e) && e.Status == status
}

// New makes a client for the server at baseURL. With a password it logs in before the first request;
// without one it works with whatever the server allows everyone (access public or public-read).
func New(baseURL, password string) (*Client, error) {
	base, err := url.Parse(strings.TrimRight(baseURL, "/"))
	if err != nil || (base.Scheme != "http" && base.Scheme != "https") || base.Host == "" {
		return nil, fmt.Errorf("PHPAD_URL must be an http or https address, got %q", baseURL)
	}
	jar, _ := cookiejar.New(nil)
	id := make([]byte, 8)
	_, _ = rand.Read(id)
	return &Client{
		base:     base,
		password: password,
		http:     &http.Client{Jar: jar, Timeout: 60 * time.Second},
		clientID: "mcp" + base64.RawURLEncoding.EncodeToString(id),
	}, nil
}

// PadURL is the address of a pad for people.
func (c *Client) PadURL(id string) string {
	return c.base.String() + "/p/" + id
}

// Me returns the session's rights, logging in first if needed.
func (c *Client) Me(ctx context.Context) (*Me, error) {
	c.mu.Lock()
	me := c.me
	c.mu.Unlock()
	if me != nil {
		return me, nil
	}
	return c.session(ctx)
}

// session logs in (with a password) and loads /api/me.
func (c *Client) session(ctx context.Context) (*Me, error) {
	if c.password != "" {
		if err := c.do(ctx, http.MethodPost, "/api/login", map[string]string{"password": c.password}, nil, false); err != nil {
			if IsStatus(err, 403) {
				return nil, ErrWrongPassword
			}
			return nil, fmt.Errorf("login: %w", err)
		}
	}
	var me Me
	if err := c.do(ctx, http.MethodGet, "/api/me", nil, &me, false); err != nil {
		return nil, err
	}
	c.mu.Lock()
	c.me, c.csrf = &me, me.CSRF
	c.mu.Unlock()
	return &me, nil
}

// call makes an API request in the session. A 401, or a 403 for the CSRF token, means the login ended
// (password changed, server secret rotated): it logs in again once and repeats the request.
func (c *Client) call(ctx context.Context, method, path string, body, out any) error {
	if _, err := c.Me(ctx); err != nil {
		return err
	}
	err := c.do(ctx, method, path, body, out, true)
	var e *Error
	if errors.As(err, &e) && (e.Status == 401 || (e.Status == 403 && strings.Contains(e.Message, "CSRF"))) {
		if _, err := c.session(ctx); err != nil {
			return err
		}
		return c.do(ctx, method, path, body, out, true)
	}
	return err
}

func (c *Client) do(ctx context.Context, method, path string, body, out any, withCSRF bool) error {
	for attempt := 0; ; attempt++ {
		err := c.once(ctx, method, path, body, out, withCSRF)
		// 503: the server is busy (database lock), nothing is wrong; the browser retries soon too
		if !IsStatus(err, 503) || attempt >= 5 {
			return err
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(time.Duration(300+attempt*300) * time.Millisecond):
		}
	}
}

func (c *Client) once(ctx context.Context, method, path string, body, out any, withCSRF bool) error {
	var reader io.Reader
	if body != nil {
		data, err := json.Marshal(body)
		if err != nil {
			return err
		}
		reader = bytes.NewReader(data)
	}
	req, err := http.NewRequestWithContext(ctx, method, c.base.String()+path, reader)
	if err != nil {
		return err
	}
	req.Header.Set("X-Client-Id", c.clientID)
	req.Header.Set("Accept", "application/json")
	if body != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	if withCSRF && method != http.MethodGet {
		c.mu.Lock()
		if c.csrf != "" {
			req.Header.Set("X-CSRF-Token", c.csrf)
		}
		c.mu.Unlock()
	}
	res, err := c.http.Do(req)
	if err != nil {
		return err
	}
	defer res.Body.Close()
	data, err := io.ReadAll(io.LimitReader(res.Body, 64<<20))
	if err != nil {
		return err
	}
	if res.StatusCode < 200 || res.StatusCode > 299 {
		var e struct {
			Error string `json:"error"`
		}
		msg := strings.TrimSpace(string(data))
		if json.Unmarshal(data, &e) == nil && e.Error != "" {
			msg = e.Error
		}
		if len(msg) > 300 {
			msg = msg[:300] + "…"
		}
		return &Error{Status: res.StatusCode, Message: msg}
	}
	if out == nil {
		return nil
	}
	return json.Unmarshal(data, out)
}
