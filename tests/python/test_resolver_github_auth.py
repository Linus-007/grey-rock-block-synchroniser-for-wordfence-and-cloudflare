"""Offline security regressions for the real WP-CLI release resolver."""

import ast
import io
import json
import os
from pathlib import Path
import unittest
from unittest import mock
import urllib.error
import urllib.request


ROOT = Path(__file__).resolve().parents[2]
RESOLVER = ROOT / "scripts/resolve-test-session.sh"
API = "https://api.github.com/repos/wp-cli/wp-cli/releases/latest"


def load_get_json():
    """Compile the actual resolver function, not a duplicate implementation."""
    text = RESOLVER.read_text(encoding="utf-8")
    marker = "<<'PYTHON'\n"

    if text.count(marker) != 1:
        raise RuntimeError("Unexpected resolver Python structure.")

    source = text.split(marker, 1)[1].split("\nPYTHON\n", 1)[0]
    tree = ast.parse(source)

    functions = [
        node for node in tree.body
        if isinstance(node, ast.FunctionDef) and node.name == "get_json"
    ]

    if len(functions) != 1:
        raise RuntimeError("Expected exactly one get_json function.")

    module = ast.Module(body=functions, type_ignores=[])
    ast.fix_missing_locations(module)

    namespace = {
        "os": os,
        "json": json,
        "urllib": urllib,
    }

    exec(compile(module, str(RESOLVER), "exec"), namespace)
    return namespace["get_json"]


class ResolverGitHubAuthenticationTests(unittest.TestCase):

    def setUp(self):
        self.get_json = load_get_json()
        self.environment = mock.patch.dict(os.environ, {}, clear=True)
        self.environment.start()
        self.addCleanup(self.environment.stop)

    @staticmethod
    def response():
        return io.BytesIO(json.dumps({"tag_name": "v3.0.1"}).encode())

    def test_authenticated_wpcli_request(self):
        os.environ["GITHUB_ACTIONS"] = "true"
        os.environ["GITHUB_TOKEN"] = "offline-test-token"

        with mock.patch("urllib.request.build_opener") as builder, \
             mock.patch("urllib.request.urlopen") as direct:

            opener = builder.return_value
            opener.open.return_value = self.response()

            result = self.get_json(API, github_auth=True)

            self.assertEqual(result["tag_name"], "v3.0.1")
            request = opener.open.call_args.args[0]

            self.assertEqual(request.full_url, API)
            self.assertEqual(
                request.get_header("Authorization"),
                "Bearer offline-test-token",
            )

            direct.assert_not_called()

            handlers = builder.call_args.args
            self.assertEqual(len(handlers), 1)

            self.assertIsNone(
                handlers[0].redirect_request(
                    request,
                    None,
                    302,
                    "Found",
                    {},
                    "https://example.invalid/redirect",
                )
            )

    def test_wordpress_request_never_receives_token(self):
        os.environ["GITHUB_TOKEN"] = "offline-test-token"

        with mock.patch("urllib.request.urlopen") as direct, \
             mock.patch("urllib.request.build_opener") as builder:

            direct.return_value = self.response()

            self.get_json(
                "https://api.wordpress.org/core/version-check/1.7/"
            )

            request = direct.call_args.args[0]

            self.assertIsNone(request.get_header("Authorization"))
            builder.assert_not_called()

    def test_actions_requires_credential(self):
        os.environ["GITHUB_ACTIONS"] = "true"

        with mock.patch("urllib.request.urlopen") as direct, \
             mock.patch("urllib.request.build_opener") as builder:

            with self.assertRaises(RuntimeError):
                self.get_json(API, github_auth=True)

            direct.assert_not_called()
            builder.assert_not_called()

    def test_rejects_unexpected_authenticated_destination(self):
        os.environ["GITHUB_TOKEN"] = "offline-test-token"

        with self.assertRaises(ValueError):
            self.get_json(
                "https://example.invalid/credentials",
                github_auth=True,
            )

    def test_http_403_fails_closed(self):
        os.environ["GITHUB_TOKEN"] = "offline-test-token"

        with mock.patch("urllib.request.build_opener") as builder, \
             mock.patch("urllib.request.urlopen") as direct:

            builder.return_value.open.side_effect = urllib.error.HTTPError(
                API, 403, "rate limit exceeded", {}, None
            )

            with self.assertRaises(urllib.error.HTTPError) as caught:
                self.get_json(API, github_auth=True)

            self.assertEqual(caught.exception.code, 403)
            direct.assert_not_called()

    def test_local_execution_without_token(self):
        with mock.patch("urllib.request.urlopen") as direct, \
             mock.patch("urllib.request.build_opener") as builder:

            direct.return_value = self.response()

            result = self.get_json(API, github_auth=True)

            self.assertEqual(result["tag_name"], "v3.0.1")
            request = direct.call_args.args[0]
            self.assertIsNone(request.get_header("Authorization"))
            builder.assert_not_called()


    def test_all_workflow_integration_steps_have_api_credentials(self):
        """Every GitHub Actions CI resolver entry point needs a token."""
        import re

        workflow_dir = ROOT / ".github/workflows"
        discovered = []

        for workflow in sorted(workflow_dir.glob("*.yml")):
            lines = workflow.read_text(encoding="utf-8").splitlines()

            for index, line in enumerate(lines):
                if not re.match(r"^      - name: ", line):
                    continue

                end = next(
                    (
                        position
                        for position in range(index + 1, len(lines))
                        if re.match(r"^      - name: ", lines[position])
                    ),
                    len(lines),
                )

                step = "\n".join(lines[index:end])

                if "integration-test-ci.sh" not in step:
                    continue

                discovered.append((workflow.name, index + 1))

                self.assertRegex(
                    step,
                    r"(?m)^        env:$",
                    f"Missing step environment: {workflow}:{index + 1}",
                )

                self.assertIn(
                    "          GITHUB_TOKEN: " + "$" + "{{ github.token }}",
                    step.splitlines(),
                    f"Missing GitHub token: {workflow}:{index + 1}",
                )

        self.assertTrue(discovered, "No CI resolver entry points found")
        self.assertEqual(len(discovered), 3, discovered)


if __name__ == "__main__":
    unittest.main()
