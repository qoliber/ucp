"""Validate actual UCP payloads with pinned official schemas; never retrieve over HTTP."""
import argparse
import hashlib
import json
from pathlib import Path
import sys

from jsonschema import Draft202012Validator, FormatChecker
from referencing import Registry, Resource

BUNDLE = Path(__file__).parent / "schemas" / "2026-08-25"


def load_bundle():
    manifest = json.loads((BUNDLE / "manifest.json").read_text())
    resources = []
    for uri, entry in manifest["schemas"].items():
        raw = (BUNDLE / entry["path"]).read_bytes()
        if hashlib.sha256(raw).hexdigest() != entry["sha256"]:
            raise ValueError("Pinned schema checksum mismatch: " + entry["path"])
        schema = json.loads(raw)
        Draft202012Validator.check_schema(schema)
        resources.append((uri, Resource.from_contents(schema)))
    return manifest, Registry().with_resources(resources)


def validator(operation):
    manifest, registry = load_bundle()
    if operation == "business_error":
        schema = {
            "type": "object", "required": ["ucp", "messages"],
            "properties": {
                "ucp": {"$ref": manifest["source"] + "schemas/ucp.json#/$defs/error"},
                "messages": {"type": "array", "minItems": 1, "items": {
                    "$ref": manifest["source"] + "schemas/common/types/message_error.json"}},
            },
        }
    elif operation == "transport_error":
        # HTTP failures have a module-owned contract, distinct from UCP business errors.
        schema = {"type": "object", "required": ["code", "content"], "additionalProperties": False,
                  "properties": {"code": {"type": "string", "minLength": 1},
                                 "content": {"type": "string", "minLength": 1}}}
    else:
        schema = {"$ref": manifest["operations"][operation]}
    return Draft202012Validator(schema, registry=registry, format_checker=FormatChecker())


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--check-bundle", action="store_true")
    parser.add_argument("--operation")
    parser.add_argument("--payload", default="-")
    args = parser.parse_args()
    if args.check_bundle:
        manifest, registry = load_bundle()
        # Resolve every ref, including currently unused definitions, to prove offline closure.
        def check_refs(node, resolver):
            if isinstance(node, dict):
                if "$id" in node:
                    resolver = resolver.in_subresource(Resource.from_contents(node))
                for key, value in node.items():
                    if key in ("$ref", "$dynamicRef"):
                        resolver.lookup(value)
                    elif isinstance(value, (dict, list)):
                        check_refs(value, resolver)
            elif isinstance(node, list):
                for child in node:
                    check_refs(child, resolver)
        for uri, entry in manifest["schemas"].items():
            check_refs(json.loads((BUNDLE / entry["path"]).read_text()), registry.resolver(uri))
        print(f"Verified {len(manifest['schemas'])} pinned schemas and their offline references")
        return 0
    if not args.operation:
        parser.error("--operation is required unless --check-bundle is selected")
    payload = json.load(sys.stdin) if args.payload == "-" else json.loads(Path(args.payload).read_text())
    errors = list(validator(args.operation).iter_errors(payload))
    for error in errors[:10]:
        # Do not print payload values, which can include customer or configuration data.
        print("Contract violation at /" + "/".join(map(str, error.absolute_path)) + ": " + error.validator,
              file=sys.stderr)
    return int(bool(errors))


if __name__ == "__main__":
    sys.exit(main())
