#!/usr/bin/env python3
"""Register or update the development employee credential configuration in Certify.

Idempotent: creates the configuration if absent, otherwise updates it from
deploy/config/credentials/. Uses the loopback gateway only.
"""
import base64
import copy
import sys

import siglib


def build_payload(definition):
    payload = copy.deepcopy(definition)
    template_path = siglib.CREDENTIAL_DEFINITION.parent / payload.pop('vcTemplateFile')
    payload['vcTemplate'] = base64.b64encode(template_path.read_bytes()).decode()
    return payload


def main():
    definition = siglib.load_definition()
    config_id = definition['credentialConfigKeyId']
    payload = build_payload(definition)
    path = f'/v1/certify/credential-configurations/{config_id}'
    status, existing = siglib.request('GET', path)
    if siglib.has_errors(status, existing):
        status, result = siglib.request('POST', '/v1/certify/credential-configurations', payload)
        action = 'Created'
    else:
        status, result = siglib.request('PUT', path, payload)
        action = 'Updated'
    if siglib.has_errors(status, result):
        sys.exit(f'FAIL {action.lower()} {config_id} (HTTP {status}): {result}')

    status, metadata = siglib.request('GET', '/.well-known/openid-credential-issuer')
    supported = metadata.get('credential_configurations_supported', {}) if isinstance(metadata, dict) else {}
    if config_id not in supported:
        sys.exit(f'FAIL {config_id} missing from issuer metadata: {metadata}')
    print(f'{action} {config_id}: format={supported[config_id].get("format")} '
          f'vct={supported[config_id].get("vct")}')


if __name__ == '__main__':
    main()
