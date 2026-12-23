// Package ydoc runs Yjs inside goja: the same Yjs the browser uses (see connector/js/shim.js), so the
// connector never needs its own CRDT implementation. The server stores updates as they are and every
// browser applies them, so an update Yjs would read differently would break a pad for everyone.
package ydoc

import (
	"crypto/rand"
	_ "embed"
	"errors"
	"fmt"
	"strconv"
	"sync"

	"github.com/dop251/goja"
)

//go:embed yjs.js
var bundle string

// Op is one piece of an edit over a document's text: Keep or Delete a piece of the current text, or Insert one.
type Op struct {
	Kind byte // '=', '-' or '+'
	Text string
}

const (
	Keep   = '='
	Delete = '-'
	Insert = '+'
)

// Runtime is one JavaScript engine with Yjs loaded. goja is not safe for concurrent use: every call locks.
type Runtime struct {
	mu     sync.Mutex
	vm     *goja.Runtime
	newDoc goja.Callable
	free   goja.Callable
	apply  goja.Callable
	text   goja.Callable
	edit   goja.Callable
	state  goja.Callable
}

// New starts an engine and loads Yjs into it.
func New() (*Runtime, error) {
	vm := goja.New()
	// Yjs picks random client ids with crypto.getRandomValues (lib0/webcrypto)
	cryptoObj := vm.NewObject()
	if err := cryptoObj.Set("getRandomValues", func(call goja.FunctionCall) goja.Value {
		arr := call.Argument(0).ToObject(vm)
		n := int(arr.Get("length").ToInteger())
		size := int(arr.Get("BYTES_PER_ELEMENT").ToInteger())
		buf := make([]byte, n*size)
		if _, err := rand.Read(buf); err != nil {
			panic(vm.NewGoError(err))
		}
		// a typed array of any element size, filled element by element
		for i := range n {
			var v uint64
			for _, b := range buf[i*size : (i+1)*size] {
				v = v<<8 | uint64(b)
			}
			_ = arr.Set(strconv.Itoa(i), v)
		}
		return arr
	}); err != nil {
		return nil, err
	}
	if err := vm.Set("crypto", cryptoObj); err != nil {
		return nil, err
	}
	if _, err := vm.RunScript("yjs.js", bundle); err != nil {
		return nil, fmt.Errorf("loading Yjs: %w", err)
	}
	api := vm.Get("ydoc").ToObject(vm)
	r := &Runtime{vm: vm}
	for name, dst := range map[string]*goja.Callable{
		"newDoc": &r.newDoc, "freeDoc": &r.free, "apply": &r.apply, "text": &r.text, "edit": &r.edit, "state": &r.state,
	} {
		fn, ok := goja.AssertFunction(api.Get(name))
		if !ok {
			return nil, fmt.Errorf("yjs.js has no function %s", name)
		}
		*dst = fn
	}
	return r, nil
}

// Doc is one Yjs document in a Runtime.
type Doc struct {
	r      *Runtime
	handle goja.Value
}

// NewDoc makes an empty document with a fresh random client id. Never reuse a client id for diverging
// states: a new process or a fresh load gets a new Doc.
func (r *Runtime) NewDoc() (*Doc, error) {
	r.mu.Lock()
	defer r.mu.Unlock()
	h, err := r.newDoc(goja.Undefined())
	if err != nil {
		return nil, err
	}
	return &Doc{r: r, handle: h}, nil
}

// Free releases the document.
func (d *Doc) Free() {
	d.r.mu.Lock()
	defer d.r.mu.Unlock()
	_, _ = d.r.free(goja.Undefined(), d.handle)
}

// Apply applies a stored update. An update Yjs refuses is skipped and reported, like applySafely() in the
// browser.
func (d *Doc) Apply(update []byte) error {
	d.r.mu.Lock()
	defer d.r.mu.Unlock()
	v, err := d.r.apply(goja.Undefined(), d.handle, d.r.vm.ToValue(d.r.vm.NewArrayBuffer(update)))
	if err != nil {
		return err
	}
	if msg := v.String(); msg != "" {
		return errors.New(msg)
	}
	return nil
}

// Text is the document's Markdown.
func (d *Doc) Text() (string, error) {
	d.r.mu.Lock()
	defer d.r.mu.Unlock()
	v, err := d.r.text(goja.Undefined(), d.handle)
	if err != nil {
		return "", err
	}
	return v.String(), nil
}

// Edit applies ops to the text and returns the Yjs update to send, nil if nothing changed. Keep and
// Delete pieces must match the current text in order and cover all of it.
func (d *Doc) Edit(ops []Op) ([]byte, error) {
	d.r.mu.Lock()
	defer d.r.mu.Unlock()
	list := make([]any, len(ops))
	for i, op := range ops {
		list[i] = []any{string(op.Kind), op.Text}
	}
	v, err := d.r.edit(goja.Undefined(), d.handle, d.r.vm.ToValue(list))
	if err != nil {
		return nil, err
	}
	return exportBytes(v)
}

// State is the whole document as one update, what a checkpoint stores.
func (d *Doc) State() ([]byte, error) {
	d.r.mu.Lock()
	defer d.r.mu.Unlock()
	v, err := d.r.state(goja.Undefined(), d.handle)
	if err != nil {
		return nil, err
	}
	return exportBytes(v)
}

func exportBytes(v goja.Value) ([]byte, error) {
	if goja.IsNull(v) || goja.IsUndefined(v) {
		return nil, nil
	}
	buf, ok := v.Export().(goja.ArrayBuffer)
	if !ok {
		return nil, fmt.Errorf("expected an ArrayBuffer, got %T", v.Export())
	}
	return append([]byte(nil), buf.Bytes()...), nil
}
