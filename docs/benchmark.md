# Benchmark: phPad, HedgeDoc and Docmost on a Raspberry Pi 3

Measured on 2026-11-27. All three were installed with Docker Compose on the same Raspberry Pi, run one at a time, and measured with no load and three load levels. phPad is the current version (665a07a, the real Docker image built on the Pi); the benchmark found several problems in earlier versions, which were fixed along the way (see "How phPad got there").

## Summary

- **Memory:** phPad needs 48–71 MB, HedgeDoc 189–364 MB, Docmost 320–385 MB (app plus database).
- **Latency:** at low and mid load all three deliver a keystroke to the others in under 25 ms at p99 (Docmost: 76 ms at mid load); HedgeDoc and Docmost are faster in the median (3–4 ms against 7 ms). With 60 people typing, median delivery is 17 ms for phPad, 190 ms for HedgeDoc and 10 ms for Docmost, and p99 83, 440 and 295 ms.
- **CPU:** phPad costs the most per keystroke: at high load 3.08 of the Pi's 4 cores, against 1.20 (HedgeDoc, whose single Node process is at its limit) and 0.97 (Docmost). Each edit is an HTTP request through PHP-FPM, where the others handle a message on an open WebSocket.
- **SD card writes:** 17–159 KB/s for phPad, 19–71 KB/s for HedgeDoc, under 30 KB/s for Docmost.
- **Errors:** none in any app at any level, and every document converged.

## Setup

|          |                                                                              |
| -------- | ---------------------------------------------------------------------------- |
| Hardware | Raspberry Pi 3 Model B Rev 1.2: 4 × Cortex-A53 at 1.2 GHz, 1 GB RAM, SD card |
| OS       | Debian 13 (trixie), Docker 26.1.5, Compose 2.26.1                            |
| Load     | generated on a separate machine in the same LAN                              |

| App      | Version | Containers                                          | Storage                                                |
| -------- | ------- | --------------------------------------------------- | ------------------------------------------------------ |
| phPad    | 665a07a | 1: nginx with nchan, PHP-FPM 8.4 (16 workers), APCu | SQLite                                                 |
| HedgeDoc | 1.12.0  | 2: HedgeDoc (Node), PostgreSQL 16                   | PostgreSQL, as in its documented Compose setup         |
| Docmost  | 0.98.0  | 3: Docmost (Node), PostgreSQL 16, Redis 7           | PostgreSQL + Redis, as in its documented Compose setup |

phPad ran with `rate_limits => false`, because the whole load came from one IP address, and with a fresh database. In Docmost, a page plays the role of a pad.

## Method

Per app: start it, wait until it answers, let it settle for 60 s, then 120 s each of: no load; 5 people on 1 pad; 20 people on 4 pads; 60 people on 6 pads.

**Simulated people** behave the same in all three: put the cursor at a random place, type a burst of 10–40 keystrokes there, 80–170 ms apart (about 8 characters per second), then pause for 1–3 s. Cursor updates go out as each editor sends them: phPad's and Docmost's editors only when the cursor's relative position changes (once per burst), HedgeDoc's 50 ms after every keystroke. Each person keeps a real document (Yjs for phPad and Docmost, HedgeDoc's own OT client code), so the documents must converge.

- **phPad:** `dev/loadtest.mjs`.
- **HedgeDoc:** a socket.io client with HedgeDoc's OT client (`lib/ot/client.js`).
- **Docmost:** `@hocuspocus/provider` 4.9.0 with a Yjs document shaped like the editor's.

**Measured on the Pi, once per second:** CPU per container (cgroup `cpu.stat`); memory per container as PSS summed over its processes (`/proc/<pid>/smaps_rollup`; the Pi boots with `cgroup_disable=memory`, so the cgroup cannot show it); SD card writes for the whole Pi (`/proc/diskstats`, including Docker's logs).

**Measured by the load generator:** write latency (phPad: POST until the response; HedgeDoc: operation until the ack; Docmost: update until the server's sync acknowledgement) and delivery latency (an edit sent until another person applied it, one value per receiver). Messages/s counts all requests or WebSocket messages, cursors included; writes/s the edits among them (phPad: update POSTs, each carrying the keystrokes typed while the previous one was in flight; HedgeDoc: operations, composed while one waits for its ack; Docmost: one update per keystroke).

## Results

### No load

|          | Pi CPU avg / p95 | App CPU (cores) | App memory, PSS avg / max | SD writes |
| -------- | ---------------- | --------------- | ------------------------- | --------- |
| phPad    | 2 % / 6 %        | 0.00            | 48 / 48 MB                | 1 KB/s    |
| HedgeDoc | 4 % / 20 %       | 0.09            | 189 / 245 MB              | 3 KB/s    |
| Docmost  | 3 % / 9 %        | 0.05            | 320 / 321 MB              | 0 KB/s    |

### Low load: 5 people on 1 pad

|          | Pi CPU avg / p95 | App CPU (cores) | App memory, PSS avg / max | SD writes | Messages/s | Writes/s | Write p50 / p95 / p99 | Delivery p50 / p95 / p99 | Errors |
| -------- | ---------------- | --------------- | ------------------------- | --------- | ---------- | -------- | --------------------- | ------------------------ | ------ |
| phPad    | 7 % / 13 %       | 0.21            | 50 / 51 MB                | 17 KB/s   | 22         | 21       | 10 / 13 / 15 ms       | 7 / 10 / 12 ms           | 0      |
| HedgeDoc | 8 % / 26 %       | 0.25            | 205 / 255 MB              | 19 KB/s   | 47         | 23       | 3 / 5 / 9 ms          | 3 / 6 / 10 ms            | 0      |
| Docmost  | 6 % / 13 %       | 0.16            | 332 / 337 MB              | 10 KB/s   | 24         | 24       | 3 / 6 / 10 ms         | 4 / 8 / 13 ms            | 0      |

### Mid load: 20 people on 4 pads

|          | Pi CPU avg / p95 | App CPU (cores) | App memory, PSS avg / max | SD writes | Messages/s | Writes/s | Write p50 / p95 / p99 | Delivery p50 / p95 / p99 | Errors |
| -------- | ---------------- | --------------- | ------------------------- | --------- | ---------- | -------- | --------------------- | ------------------------ | ------ |
| phPad    | 21 % / 28 %      | 0.72            | 61 / 62 MB                | 66 KB/s   | 84         | 80       | 9 / 15 / 19 ms        | 7 / 11 / 15 ms           | 0      |
| HedgeDoc | 16 % / 37 %      | 0.53            | 248 / 298 MB              | 39 KB/s   | 190        | 93       | 2 / 10 / 20 ms        | 3 / 11 / 20 ms           | 0      |
| Docmost  | 13 % / 25 %      | 0.41            | 364 / 374 MB              | 5 KB/s    | 97         | 93       | 3 / 7 / 83 ms         | 4 / 9 / 76 ms            | 0      |

### High load: 60 people on 6 pads

|          | Pi CPU avg / p95 | App CPU (cores) | App memory, PSS avg / max | SD writes | Messages/s | Writes/s | Write p50 / p95 / p99 | Delivery p50 / p95 / p99 | Errors |
| -------- | ---------------- | --------------- | ------------------------- | --------- | ---------- | -------- | --------------------- | ------------------------ | ------ |
| phPad    | 83 % / 94 %      | 3.08            | 58 / 71 MB                | 159 KB/s  | 243        | 233      | 24 / 65 / 97 ms       | 17 / 53 / 83 ms          | 0      |
| HedgeDoc | 38 % / 55 %      | 1.20            | 308 / 364 MB              | 71 KB/s   | 469        | 180      | 189 / 338 / 438 ms    | 190 / 339 / 440 ms       | 0      |
| Docmost  | 30 % / 38 %      | 0.97            | 381 / 385 MB              | 27 KB/s   | 288        | 277      | 7 / 73 / 307 ms       | 10 / 81 / 295 ms         | 0      |

## How phPad got there

The first run (the released image 457bab9) showed problems in phPad. Each fix was measured on its own. The first group of numbers is from an earlier load model that sent a cursor update with every batch while typing (editors do not do that), so they compare only with each other.

| Variant (earlier load model)                                           | mid: delivery p50 / p99, errors | high: requests/s, delivery p50 / p99, errors |
| ---------------------------------------------------------------------- | ------------------------------- | -------------------------------------------- |
| 457bab9 (released)                                                     | 26 / 1114 ms, 2                 | 96, 258 / 2214 ms, 10                        |
| + persistent SQLite connections (4978053)                              | 12 / 1113 ms, 7                 | 101, 197 / 3072 ms, 2                        |
| + config cache in APCu (4b822df)                                       | 9 / 33 ms, 0                    | 211, 143 / 287 ms, 0                         |
| + publish over a Unix socket, no access log for live traffic (999c80e) | 8 / 27 ms, 0                    | 240, 113 / 285 ms, 0                         |

| Variant (realistic load model)                        | low: SD writes | mid: SD writes | high: edits/s, delivery p50 / p95 / p99, SD writes |
| ----------------------------------------------------- | -------------- | -------------- | -------------------------------------------------- |
| 999c80e                                               | 298 KB/s       | 1221 KB/s      | 174, 62 / 278 / 795 ms, 3836 KB/s                  |
| + checkpoint after the response, 1 KB pages (c6119ae) | 91 KB/s        | 367 KB/s       | 199, 47 / 146 / 293 ms, 2073 KB/s                  |
| + write buffer in APCu (33840f0)                      | 17 KB/s        | 71 KB/s        | 229, 19 / 58 / 88 ms, 158 KB/s                     |

What each fix was about:

1. **The WAL was deleted after nearly every request.** SQLite checkpoints and deletes the WAL when the last connection closes, and PHP-FPM closed its connection after every request: 1.6 MB/s of SD card writes with 5 people. Persistent connections fixed it (cut to 304 KB/s).
2. **nchan publishes filled the kernel's connection-tracking table.** Every publish was a new TCP connection; with Docker's firewall rules the kernel tracks each for 120 s after it closes, and the Pi's table holds 7680. From about 20 people on, publishes were dropped and edits arrived only with the next catch-up. Publishing over a Unix socket fixed it.
3. **Half of a request's CPU went into the same setup every time.** Profiled per phase on the Pi (8.0 ms CPU per update POST): loading the config 1.0 ms, opening SQLite with the migration check 1.0 ms, the cookie check 0.6 ms, the version header 0.5 ms, routing and the body 1.0 ms, storing the edit 1.2 ms, the publish 1.8 ms, the response 0.7 ms. Caching the config, the version header and the migration check in APCu cut CPU at mid load by a fifth.
4. **SQLite's automatic checkpoint ran inside a request, and pages were 4 KB.** Checkpointing after the response and 1 KB pages more than halved the p99 and the SD card writes.
5. **One commit per edit.** The write buffer keeps edits in APCu and writes them together every 2 s: p99 293 → 88 ms, SD card writes 2.1 MB/s → 158 KB/s.

## What a crash loses

|                              | phPad                                                                                     | HedgeDoc 1.12                                          | Docmost 0.98                                                                                               |
| ---------------------------- | ----------------------------------------------------------------------------------------- | ------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------- |
| The app or container crashes | up to about 2 s (the write buffer); nothing with `PHPAD_WRITE_BUFFER_SECONDS=0`           | up to about 1 s: changed notes are saved once a second | up to 45 s on the server: saved 10 s after the last change, at the latest 45 s after the first unsaved one |
| Power cut, kernel crash      | up to about 30 s: SQLite's commits sit in the page cache until the kernel writes them out | about 1 s: PostgreSQL syncs every commit               | up to 45 s                                                                                                 |

Docmost's browsers keep the whole document and send the server what it is missing when they reconnect, so its window only loses data if no tab with those edits reconnects. phPad's browser did not send its state back when this was measured; it does now (after a reconnect, an open tab sends the server what it is missing), so the same holds for phPad. What HedgeDoc's client does on reconnect was not checked, nor were graceful shutdowns.

## Caveats

- **Power:** the sampler recorded the firmware's undervoltage and throttle flags and the real CPU clock every second. Not a single second was throttled, and under high load the CPU ran at 1200 MHz. (Later the same evening a weaker power supply throttled the Pi to 600 MHz; these runs were made with a proper one.) Earlier runs of the same versions gave the same results within about 10 %.
- One run per app and level, 120 s each.
- phPad was measured from an image built on the Pi from the released one with the changed files copied in; CI builds the real image.
- One machine generated the load for all people, from one IP.
- The page cache caused by each app is not in the memory numbers.
- SD card writes are for the whole Pi and include Docker's logs.
