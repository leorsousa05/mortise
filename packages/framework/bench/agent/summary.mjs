// One line from a headless agent's stream-json log.
import { readFileSync } from 'node:fs';
const [log, task, verdict] = process.argv.slice(2);
const events = readFileSync(log, 'utf8').trim().split('\n').map((l) => { try { return JSON.parse(l); } catch { return {}; } });
const end = events.find((e) => e.type === 'result') ?? {};
const u = end.usage ?? {};
const tokens = (u.input_tokens ?? 0) + (u.cache_creation_input_tokens ?? 0) + (u.cache_read_input_tokens ?? 0) + (u.output_tokens ?? 0);
const results = events.filter((e) => e.type === 'user').flatMap((e) => [e.message?.content].flat()).filter((c) => c?.type === 'tool_result');
const text = results.map((r) => JSON.stringify(r.content));
const errors = text.reduce((n, t) => n + (t.match(/\\"code\\": ?\\"E\d+/g)?.length ?? 0), 0);
const failed = results.filter((r) => r.is_error).length;
console.log(`${task}\t${verdict}\tturns=${end.num_turns} tokens=${tokens} usd=${end.total_cost_usd?.toFixed(2)} s=${Math.round((end.duration_ms ?? 0) / 1000)} check_errors=${errors} failed_tools=${failed} stop=${end.subtype}`);
