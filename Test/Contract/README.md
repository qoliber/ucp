# Pinned UCP contracts

The offline bundle contains the official UCP **2026-08-25** discovery and catalog schemas and their complete reference closure. `schemas/2026-08-25/manifest.json` records the canonical source URL and SHA-256 of each unmodified upstream file. Upstream schemas retain the Apache 2.0 license in `schemas/LICENSE`.

Use Python 3.12 or later in an isolated environment. `requirements.txt` pins every dependency with its SHA-256 hashes:

```sh
python -m pip install --require-hashes -r app/code/Qoliber/Ucp/Test/Contract/requirements.txt
python app/code/Qoliber/Ucp/Test/Contract/validate.py --check-bundle
python -m unittest discover -s app/code/Qoliber/Ucp/Test/Contract -v
python app/code/Qoliber/Ucp/Test/Contract/validate.py --operation search --payload response.json
```

The validator never retrieves schemas over HTTP. Missing dependencies, missing references, checksum changes and invalid payloads fail the check. Format assertions are enabled. Business errors validate official error metadata and error messages; transport errors use the module's documented HTTP envelope.

Native controller integration tests and Playwright call this same validator on actual responses, including configurable products with option selection. `UCP_CONTRACT_PYTHON` selects the Python executable for those tests. The repository has no CI configuration; these checks run through the local QA harness.

When updating the protocol version, replace the complete schema closure and hashes together, review upstream licensing, change `Protocol::VERSION`, and rerun the positive, negative and native response cases. Do not mix references from different protocol releases.
