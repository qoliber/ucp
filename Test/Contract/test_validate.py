"""Behavioral regressions for the offline schema gate."""
import copy
import unittest
from validate import validator

VERSION = "2026-08-25"
METADATA = {"version": VERSION, "status": "success", "capabilities": {
    "dev.ucp.shopping.catalog.search": [{"version": VERSION}]}}


class ContractsTest(unittest.TestCase):
    def test_empty_catalog_is_valid(self):
        validator("search").validate({"ucp": METADATA, "products": [],
                                      "pagination": {"has_next_page": False}})

    def test_missing_metadata_and_wrong_product_container_fail(self):
        for payload in ({"products": []}, {"ucp": METADATA, "products": {}},
                        {"ucp": METADATA, "products": [], "pagination": {"has_next_page": "false"}}):
            with self.subTest(payload=payload):
                self.assertTrue(list(validator("search").iter_errors(payload)))

    def test_unknown_protocol_status_fails(self):
        metadata = copy.deepcopy(METADATA)
        metadata["status"] = "okay"
        self.assertTrue(list(validator("search").iter_errors({"ucp": metadata, "products": []})))

    def test_requests_reject_invalid_known_field_types(self):
        for operation, payload in (("lookup_request", {"ids": [123]}),
                                   ("product_request", {"id": None}),
                                   ("search_request", {"pagination": []})):
            with self.subTest(operation=operation):
                self.assertTrue(list(validator(operation).iter_errors(payload)))

    def test_transport_errors_cannot_leak_exception_fields(self):
        validator("transport_error").validate({"code": "internal_error", "content": "Unavailable"})
        self.assertTrue(list(validator("transport_error").iter_errors(
            {"code": "internal_error", "content": "Unavailable", "trace": "private"})))

    def test_product_money_must_use_nonnegative_integer_minor_units(self):
        variant = {"id": "variant", "title": "Test variant", "description": {"plain": "Test"},
                   "price": {"amount": 2100, "currency": "USD"}}
        product = {"id": "product", "title": "Test product", "description": {"plain": "Test"},
                   "price_range": {"min": variant["price"], "max": variant["price"]}, "variants": [variant]}
        payload = {"ucp": METADATA, "products": [product]}
        validator("search").validate(payload)
        for amount in (21.25, "2100", -1):
            invalid = copy.deepcopy(payload)
            invalid["products"][0]["variants"][0]["price"]["amount"] = amount
            with self.subTest(amount=amount):
                self.assertTrue(list(validator("search").iter_errors(invalid)))

    def test_business_error_uses_official_error_metadata_and_message(self):
        metadata = copy.deepcopy(METADATA)
        metadata["status"] = "error"
        validator("business_error").validate({"ucp": metadata, "messages": [{
            "type": "error", "code": "not_found", "content": "Product not found.",
            "severity": "unrecoverable"}]})


if __name__ == "__main__":
    unittest.main()
