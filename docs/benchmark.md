# Benchmark: phPad, HedgeDoc and Docmost on a Raspberry Pi 3

Measured on 2026-11-29. All three were installed with Docker Compose on the same Raspberry Pi, run one at a time, and measured with no load and three load levels. phPad is version 2b7fa8b (its Docker image, built on the Pi) with a batch window of 100 ms; the default is 250 ms, which needs half the CPU (see [Batch window](#batch-window)). Memory and SD card writes are counted per container (cgroups), so the rest of the Pi and Docker's logs are not in them.

## Summary

- **Memory:** phPad needs 23–42 MB, HedgeDoc 263–408 MB, Docmost 416–463 MB (app plus database, page cache included); without page cache 19–31 MB, 125–245 MB and 245–315 MB.
- **Latency:** at low and mid load all three deliver a keystroke to the others in under 30 ms at p99 (Docmost: 64 ms at mid load); phPad's browser collects keystrokes for 100 ms here (250 ms by default) before it sends them, which comes on top (see [Batch window](#batch-window)). With 60 people typing, median delivery is 8 ms for phPad, 202 ms for HedgeDoc and 10 ms for Docmost, and p99 43, 481 and 216 ms.
- **CPU:** phPad costs the most per keystroke: at high load 2.19 of the Pi's 4 cores, against 1.20 (HedgeDoc, whose single Node process is at its limit) and 0.95 (Docmost). Each edit batch is an HTTP request through PHP-FPM, where the others handle a message on an open WebSocket. With the default batch window of 250 ms (`send_delay_ms`) phPad needs 1.04 cores, less than HedgeDoc; with 500 ms 0.67.
- **SD card writes:** 6–45 KB/s for phPad, 15–63 KB/s for HedgeDoc, under 20 KB/s for Docmost. phPad stores each pad's edits every 2 s as one row; HedgeDoc saves each changed note once a second, Docmost each pad's state 10 s after the last change.
- **Errors:** none in any app at any level, and every document converged.

## Setup

|          |                                                                              |
| -------- | ---------------------------------------------------------------------------- |
| Hardware | Raspberry Pi 3 Model B Rev 1.2: 4 × Cortex-A53 at 1.2 GHz, 1 GB RAM, SD card |
| OS       | Debian 13 (trixie), Docker 26.1.5, Compose 2.26.1                            |
| Load     | generated on a separate machine in the same LAN                              |

| App      | Version | Containers                                          | Storage                                                |
| -------- | ------- | --------------------------------------------------- | ------------------------------------------------------ |
| phPad    | 2b7fa8b | 1: nginx with nchan, PHP-FPM 8.4 (16 workers), APCu | SQLite                                                 |
| HedgeDoc | 1.12.0  | 2: HedgeDoc (Node), PostgreSQL 16                   | PostgreSQL, as in its documented Compose setup         |
| Docmost  | 0.98.0  | 3: Docmost (Node), PostgreSQL 16, Redis 7           | PostgreSQL + Redis, as in its documented Compose setup |

phPad ran with `rate_limits => false`, because the whole load came from one IP address, and with a fresh database. In Docmost, a page plays the role of a pad.

## Method

Per app: start it, wait until it answers, let it settle for 60 s, then 120 s each of: no load; 5 people on 1 pad; 20 people on 4 pads; 60 people on 6 pads.

**Simulated people** behave the same in all three: put the cursor at a random place, type a burst of 10–40 keystrokes there, 80–170 ms apart (about 8 characters per second), then pause for 1–3 s. Cursor updates go out as each editor sends them: phPad's and Docmost's editors only when the cursor's relative position changes (once per burst), HedgeDoc's 50 ms after every keystroke. Each person keeps a real document (Yjs for phPad and Docmost, HedgeDoc's own OT client code), so the documents must converge.

- **phPad:** `dev/loadtest.mjs`.
- **HedgeDoc:** a socket.io client with HedgeDoc's OT client (`lib/ot/client.js`).
- **Docmost:** `@hocuspocus/provider` 4.9.0 with a Yjs document shaped like the editor's.

**Measured on the Pi, once per second, per container from its cgroup:** CPU (`cpu.stat`), memory (`memory.current`, which includes the page cache the app causes; "without page cache" is `anon` + `kernel` from `memory.stat`), and SD card writes (`io.stat`, including the page cache written back for the container). Raspberry Pi OS boots with `cgroup_disable=memory`; `cgroup_enable=memory cgroup_memory=1` in `/boot/firmware/cmdline.txt` turns the memory controller back on, which is also what attributes written-back pages to the container. Docker's own logs are written by `dockerd` and not counted.

**Measured by the load generator:** write latency (phPad: POST until the response; HedgeDoc: operation until the ack; Docmost: update until the server's sync acknowledgement) and delivery latency (an edit sent until another person applied it, one value per receiver; for phPad also from the batch's first keystroke, see [Batch window](#batch-window)). Messages/s counts all requests or WebSocket messages, cursors included; writes/s the edits among them (phPad: update POSTs, each carrying the keystrokes typed while the previous one was in flight; HedgeDoc: operations, composed while one waits for its ack; Docmost: one update per keystroke).

## Results

### No load

|          | Pi CPU avg / p95 | App CPU (cores) | App memory avg / max | Without page cache | SD writes |
| -------- | ---------------- | --------------- | -------------------- | ------------------ | --------- |
| phPad    | 2 % / 6 %        | 0.00            | 23 / 23 MB           | 19 MB              | 0 KB/s    |
| HedgeDoc | 4 % / 22 %       | 0.09            | 263 / 316 MB         | 125 MB             | 1 KB/s    |
| Docmost  | 3 % / 10 %       | 0.05            | 416 / 417 MB         | 245 MB             | 0 KB/s    |

### Low load: 5 people on 1 pad

|          | Pi CPU avg / p95 | App CPU (cores) | App memory avg / max | Without page cache | SD writes | Messages/s | Writes/s | Write p50 / p95 / p99 | Delivery p50 / p95 / p99 | Errors |
| -------- | ---------------- | --------------- | -------------------- | ------------------ | --------- | ---------- | -------- | --------------------- | ------------------------ | ------ |
| phPad    | 6 % / 12 %       | 0.15            | 25 / 26 MB           | 21 MB              | 6 KB/s    | 21         | 20       | 9 / 11 / 14 ms        | 6 / 8 / 10 ms            | 0      |
| HedgeDoc | 9 % / 26 %       | 0.25            | 272 / 317 MB         | 133 MB             | 15 KB/s   | 47         | 23       | 3 / 5 / 9 ms          | 4 / 7 / 10 ms            | 0      |
| Docmost  | 6 % / 13 %       | 0.16            | 430 / 436 MB         | 256 MB             | 6 KB/s    | 24         | 23       | 3 / 6 / 9 ms          | 4 / 8 / 12 ms            | 0      |

### Mid load: 20 people on 4 pads

|          | Pi CPU avg / p95 | App CPU (cores) | App memory avg / max | Without page cache | SD writes | Messages/s | Writes/s | Write p50 / p95 / p99 | Delivery p50 / p95 / p99 | Errors |
| -------- | ---------------- | --------------- | -------------------- | ------------------ | --------- | ---------- | -------- | --------------------- | ------------------------ | ------ |
| phPad    | 17 % / 24 %      | 0.56            | 35 / 36 MB           | 31 MB              | 21 KB/s   | 84         | 80       | 8 / 12 / 15 ms        | 5 / 9 / 11 ms            | 0      |
| HedgeDoc | 17 % / 44 %      | 0.55            | 319 / 361 MB         | 182 MB             | 35 KB/s   | 192        | 94       | 2 / 13 / 27 ms        | 3 / 14 / 28 ms           | 0      |
| Docmost  | 13 % / 22 %      | 0.41            | 448 / 462 MB         | 293 MB             | 2 KB/s    | 95         | 91       | 3 / 7 / 49 ms         | 4 / 9 / 64 ms            | 0      |

### High load: 60 people on 6 pads

|          | Pi CPU avg / p95 | App CPU (cores) | App memory avg / max | Without page cache | SD writes | Messages/s | Writes/s | Write p50 / p95 / p99 | Delivery p50 / p95 / p99 | Errors |
| -------- | ---------------- | --------------- | -------------------- | ------------------ | --------- | ---------- | -------- | --------------------- | ------------------------ | ------ |
| phPad    | 61 % / 73 %      | 2.19            | 34 / 42 MB           | 28 MB              | 45 KB/s   | 247        | 237      | 12 / 31 / 53 ms       | 8 / 24 / 43 ms           | 0      |
| HedgeDoc | 38 % / 56 %      | 1.20            | 368 / 408 MB         | 245 MB             | 63 KB/s   | 459        | 170      | 201 / 355 / 479 ms    | 202 / 356 / 481 ms       | 0      |
| Docmost  | 30 % / 39 %      | 0.95            | 450 / 463 MB         | 315 MB             | 18 KB/s   | 287        | 276      | 7 / 55 / 252 ms       | 10 / 70 / 216 ms         | 0      |

## Batch window

The browser collects keystrokes for `send_delay_ms` (default 250 ms) and sends them as one request. Others see each keystroke that much later (the editor replays a batch with its typing rhythm), but a longer window means fewer requests, and phPad's CPU is per request. phPad 2b7fa8b, same load model, the load generator batching like the browser; "Keystroke" is the time from a batch's first keystroke until another person has it:

| Window           | Cores low / mid / high | Requests/s at high load | Keystroke p50 / p95 / p99 at high load | Delivery p99 at high load |
| ---------------- | ---------------------- | ----------------------- | -------------------------------------- | ------------------------- |
| 100 ms           | 0.15 / 0.56 / 2.19     | 247                     | 141 / 207 / 253 ms                     | 43 ms                     |
| 250 ms (default) | 0.09 / 0.33 / 1.04     | 131                     | 289 / 381 / 402 ms                     | 18 ms                     |
| 500 ms           | 0.06 / 0.21 / 0.67     | 84                      | 534 / 627 / 649 ms                     | 14 ms                     |

With 250 ms phPad needs less CPU than HedgeDoc (1.20 cores) at high load, and a keystroke shows up for others in about 0.3 s. SD card writes and memory hardly change (the write buffer batches either way).

## Write buffer interval

`PHPAD_WRITE_BUFFER_SECONDS` sets how long edits collect in APCu before they are written (default 2 s). Measured with phPad c8a59dd (an older version that needed more CPU), SD card writes per container; CPU, memory and latency did not change measurably with the interval:

| Interval      | low: SD writes | mid: SD writes | high: SD writes, cores, delivery p50 / p95 / p99 |
| ------------- | -------------- | -------------- | ------------------------------------------------ |
| 2 s (default) | 4.8 KB/s       | 20 KB/s        | 44 KB/s, 3.11, 18 / 57 / 94 ms                   |
| 5 s           | 4.7 KB/s       | 14 KB/s        | 28 KB/s, 3.12, 18 / 58 / 88 ms                   |
| 10 s          | 3.8 KB/s       | 10 KB/s        | 22 KB/s, 3.14, 18 / 57 / 85 ms                   |

A longer interval writes less, but a PHP-FPM crash or restart loses up to that many seconds on the server (open tabs send them back when they reconnect). The default is 2 s.

## What a crash loses

|                              | phPad                                                                                     | HedgeDoc 1.12                                          | Docmost 0.98                                                                                               |
| ---------------------------- | ----------------------------------------------------------------------------------------- | ------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------- |
| The app or container crashes | up to about 2 s (the write buffer); nothing with `PHPAD_WRITE_BUFFER_SECONDS=0`           | up to about 1 s: changed notes are saved once a second | up to 45 s on the server: saved 10 s after the last change, at the latest 45 s after the first unsaved one |
| Power cut, kernel crash      | up to about 30 s: SQLite's commits sit in the page cache until the kernel writes them out | about 1 s: PostgreSQL syncs every commit               | up to 45 s                                                                                                 |

Docmost's and phPad's browsers keep the whole document and send the server what it is missing when they reconnect, so these windows only lose data if no tab with those edits reconnects (for phPad see [Storage](storage.md#what-a-crash-loses); a restart under load loses nothing, see [Live sync](sync.md#load-test)). What HedgeDoc's client does on reconnect was not checked.

## Caveats

- **Power:** the sampler recorded the firmware's undervoltage and throttle flags and the real CPU clock every second. Not a single second was throttled, and under high load the CPU ran at 1200 MHz.
- One run per app and level, 120 s each.
- phPad's image was built on the Pi from the repository at that commit, with the project's Dockerfile.
- One machine generated the load for all people, from one IP.
- The page cache share of the cgroup memory varies between runs of the same version (phPad idle: 23–44 MB, always about 20 MB without page cache).
- The memory numbers include the page cache each app causes (for HedgeDoc and Docmost mostly PostgreSQL's); the kernel can reclaim it under memory pressure. "Without page cache" is the lower bound.
