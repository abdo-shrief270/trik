#!/usr/bin/env python3
"""The public API's own documents, generated from the contract (#288).

Reads packages/contracts/openapi/trik.v1.yaml and writes:
  - apps/api/resources/openapi/public.v1.json: an OpenAPI 3.1 document with only the public API (every path under
    /public/ and /track/, the developer webhook) and the components they reference. The API serves it at
    GET /v1/public/openapi.json.
  - docs/api/trik-public-api.postman_collection.json: a Postman (v2.1) collection of the same operations, with a
    `baseUrl` and an `apiKey` variable (Bearer auth) and an Idempotency-Key filled with {{$guid}} where one is needed.

Run it after changing a public operation in the contract:  python3 scripts/developer/public-api.py
`--check` writes nothing and exits 1 when a committed file is out of date (DeveloperDocumentsTest checks the paths too).
Needs PyYAML.
"""
import copy
import json
import sys
from pathlib import Path

import yaml

ROOT = Path(__file__).resolve().parents[2]
CONTRACT = ROOT / 'packages/contracts/openapi/trik.v1.yaml'
SPEC = ROOT / 'apps/api/resources/openapi/public.v1.json'
POSTMAN = ROOT / 'docs/api/trik-public-api.postman_collection.json'
PUBLIC_PREFIXES = ('/public/', '/track/')
PUBLIC_WEBHOOKS = ('developerEvent',)
METHODS = ('get', 'post', 'put', 'patch', 'delete')


def refs(node, found):
    if isinstance(node, dict):
        for k, v in node.items():
            if k == '$ref' and isinstance(v, str) and v.startswith('#/components/'):
                found.add(v)
            else:
                refs(v, found)
    elif isinstance(node, list):
        for v in node:
            refs(v, found)


def spec(doc):
    paths = {p: copy.deepcopy(ops) for p, ops in doc['paths'].items() if p.startswith(PUBLIC_PREFIXES)}
    for ops in paths.values():
        for method in METHODS:
            if method in ops:
                ops[method]['tags'] = ['Public API']
    hooks = {k: copy.deepcopy(v) for k, v in doc.get('webhooks', {}).items() if k in PUBLIC_WEBHOOKS}
    out = {
        'openapi': doc['openapi'],
        'info': {'title': 'Trik public API', 'version': doc['info']['version'],
                 'description': next(t['description'] for t in doc['tags'] if t['name'] == 'Public API')},
        'servers': [s for s in doc['servers'] if 'localhost' not in s['url']],
        'security': [{'developerApiKey': []}],
        'tags': [{'name': 'Public API'}],
        'paths': paths,
        'webhooks': hooks,
        'components': {'securitySchemes': {'developerApiKey': doc['components']['securitySchemes']['developerApiKey']}},
    }
    # the referenced components, and what they reference, transitively
    seen = set()
    todo = set()
    refs(paths, todo)
    refs(hooks, todo)
    while todo:
        ref = todo.pop()
        if ref in seen:
            continue
        seen.add(ref)
        _, _, kind, name = ref.split('/', 3)
        node = doc['components'][kind][name]
        out['components'].setdefault(kind, {})[name] = copy.deepcopy(node)
        refs(node, todo)
    out['components'] = {kind: dict(sorted(out['components'][kind].items())) for kind in sorted(out['components'])}
    return out


def example(schema, components, depth=0):
    if depth > 6 or not isinstance(schema, dict):
        return None
    if '$ref' in schema:
        _, _, kind, name = schema['$ref'].split('/', 3)
        return example(components.get(kind, {}).get(name, {}), components, depth + 1)
    if 'example' in schema:
        return schema['example']
    t = schema.get('type')
    if isinstance(t, list):
        t = next((x for x in t if x != 'null'), None)
    if 'enum' in schema:
        return schema['enum'][0]
    if t == 'object':
        props = schema.get('properties', {})
        required = schema.get('required', list(props))
        return {k: example(v, components, depth + 1) for k, v in props.items() if k in required}
    if t == 'array':
        return []
    if t == 'integer':
        return 1
    if t == 'boolean':
        return False
    if t == 'string':
        return {'uuid': '00000000-0000-0000-0000-000000000000', 'uri': 'https://example.com/hook', 'date-time': '2026-12-17T10:00:00Z'}.get(schema.get('format'), 'string')
    return None


def postman(public):
    components = public['components']
    items = []
    for path, ops in public['paths'].items():
        for method in METHODS:
            if method not in ops:
                continue
            op = ops[method]
            segments = [('{{' + s[1:-1] + '}}' if s.startswith('{') else s) for s in path.strip('/').split('/')]
            headers = [{'key': 'Accept', 'value': 'application/json'}]
            for p in op.get('parameters', []):
                if p.get('in') == 'header' and p.get('name') == 'Idempotency-Key':
                    headers.append({'key': 'Idempotency-Key', 'value': '{{$guid}}'})
            request = {
                'method': method.upper(),
                'header': headers,
                'url': {'raw': '{{baseUrl}}/' + '/'.join(segments), 'host': ['{{baseUrl}}'], 'path': segments},
                'description': op.get('description', ''),
            }
            if op.get('security') == []:
                request['auth'] = {'type': 'noauth'}
            body = op.get('requestBody', {}).get('content', {}).get('application/json', {}).get('schema')
            if body is not None:
                headers.append({'key': 'Content-Type', 'value': 'application/json'})
                request['body'] = {'mode': 'raw', 'raw': json.dumps(example(body, components), indent=2, ensure_ascii=False)}
            items.append({'name': op.get('summary', op['operationId']), 'request': request})
    variables = sorted({s[2:-2] for i in items for s in i['request']['url']['path'] if s.startswith('{{')})
    return {
        'info': {'name': 'Trik public API', 'schema': 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json',
                 'description': 'Generated from packages/contracts/openapi/trik.v1.yaml by scripts/developer/public-api.py. Set apiKey to a developer key (trk_dev_… or trk_test_… for the sandbox).'},
        'auth': {'type': 'bearer', 'bearer': [{'key': 'token', 'value': '{{apiKey}}', 'type': 'string'}]},
        'variable': [{'key': 'baseUrl', 'value': public['servers'][0]['url']}, {'key': 'apiKey', 'value': ''}] + [{'key': v, 'value': ''} for v in variables],
        'item': items,
    }


def main():
    doc = yaml.safe_load(CONTRACT.read_text())
    public = spec(doc)
    outputs = {SPEC: public, POSTMAN: postman(public)}
    stale = []
    for path, data in outputs.items():
        text = json.dumps(data, indent=2, ensure_ascii=False) + '\n'
        if '--check' in sys.argv:
            if not path.exists() or path.read_text() != text:
                stale.append(str(path.relative_to(ROOT)))
        else:
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text(text)
    if stale:
        print('Out of date (run python3 scripts/developer/public-api.py): ' + ', '.join(stale))
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())
