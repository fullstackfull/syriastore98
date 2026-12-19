# Architecture graph generator

Builds the sanitized, first-party architecture graph in `../graphify-out/`.

```bash
python3 docs/architecture/tools/build-graph.py .        # -> ../graphify-out/graph.json
python3 docs/architecture/tools/generate-viewer.py .    # -> ../graphify-out/graph.html
```

`build-graph.py` also rewrites the **measured sections** of `../graphify-out/GRAPH_REPORT.md`
— its source commit, the counts, the tenancy facts and the highest-degree table — in place,
between `<!-- GENERATED:... -->` markers. Every other line of that report is hand-written
analysis and is left untouched, so do not generate the whole file.

**This used to say "then update GRAPH_REPORT.md by hand, in particular its source commit".**
A faithful re-run therefore left the report describing the PREVIOUS tree — a commit, a date
and twenty-one category counts that no longer matched the data beside them — with no error
and nothing in the suite asserting any of it (GAP-1437). A report whose SHA does not match
the tree it describes is worse than no report, which is exactly why the step cannot be a
manual one.

| file | role |
|---|---|
| `strip-comments.php` | mirrors first-party PHP through `token_get_all()`, dropping comments and preserving line numbers |
| `build-graph.py` | parses the stripped source into nodes/edges + `meta`; deterministic layout; splices the report's measured sections |
| `generate-viewer.py` | renders `graph.json` into a self-contained offline `graph.html` |

## Requirements

`php`, `git`, Python 3 standard library. **Nothing else, and no network access.** The generator
opens no socket; the viewer it produces makes no request (measured, see `GRAPH_REPORT.md` §8).

## Three rules that are not style preferences

1. **Never parse PHP with a regex over raw source.** Comments are stripped with PHP's own tokenizer
   first. This repository has been bitten eight times by censuses satisfied or broken by prose
   *about* the thing being measured.
2. **Read a config by evaluating it, not by matching it.** `config/tenancy.php` and
   `bootstrap/app.php` are read through PHP. The first version of `tenancy_facts()` regexed the raw
   config and reported **6** scoped models against a real **11**, because the file's commentary
   quotes the strings the regex looked for. `env()` is shimmed to return declared defaults, so no
   `.env` is read and no secret can reach the artifact.
3. **Scope is an allowlist, never a denylist.** First-party directories are named explicitly;
   everything else — `vendor/`, all 70 `packages/workdo/` modules, `storage/`, `uploads/`, dumps,
   secrets, PII, incident #120 — is excluded by not being named. A denylist is always short by the
   one nobody thought of.

## Why not Graphify

The owner permits Graphify extraction **only if local-only operation can be verified**. Its docs say
code parsing is local but do not establish zero egress, and its hosted MCP and semantic passes are
authenticated remote services. Against private repositories with an open data-exposure incident,
that condition is unmet, so extraction is not run. See `GRAPH_REPORT.md` §0.

## After changing the graph

Re-run the sanitization and egress checks described in `GRAPH_REPORT.md` §8 before committing. The
artifacts go into a private repository and a graph that leaks a path or phones home is a worse
problem than a stale graph.
