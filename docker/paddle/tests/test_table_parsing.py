import importlib.util
import os
import sys
import types
import unittest
from contextlib import contextmanager
from pathlib import Path


ROOT_DIR = Path(__file__).resolve().parents[3]
MODULE_PATH = ROOT_DIR / "docker" / "paddle" / "unified_api.py"


@contextmanager
def fastapi_stubs():
    original_fastapi = sys.modules.get("fastapi")
    original_responses = sys.modules.get("fastapi.responses")
    fastapi = types.ModuleType("fastapi")
    responses = types.ModuleType("fastapi.responses")
    class FastAPI:
        def __init__(self, *args, **kwargs): pass
        def on_event(self, *args, **kwargs): return lambda fn: fn
        def get(self, *args, **kwargs): return lambda fn: fn
        def post(self, *args, **kwargs): return lambda fn: fn
    class HTTPException(Exception): pass
    class UploadFile: pass
    class JSONResponse: pass
    fastapi.FastAPI = FastAPI
    fastapi.File = lambda *a, **kw: None
    fastapi.UploadFile = UploadFile
    fastapi.HTTPException = HTTPException
    responses.JSONResponse = JSONResponse
    sys.modules["fastapi"] = fastapi
    sys.modules["fastapi.responses"] = responses
    try:
        yield
    finally:
        if original_fastapi is not None:
            sys.modules["fastapi"] = original_fastapi
        else:
            sys.modules.pop("fastapi", None)
        if original_responses is not None:
            sys.modules["fastapi.responses"] = original_responses
        else:
            sys.modules.pop("fastapi.responses", None)


def load_module():
    with fastapi_stubs():
        spec = importlib.util.spec_from_file_location("unified_api_table_test_target", MODULE_PATH)
        module = importlib.util.module_from_spec(spec)
        assert spec.loader is not None
        spec.loader.exec_module(module)
        return module


class ParseHtmlTableTest(unittest.TestCase):
    """Tests for _parse_html_table — HTML table post-processing."""

    @classmethod
    def setUpClass(cls):
        cls.module = load_module()

    def test_preserves_colspan_and_rowspan(self):
        html = '<table><tr><td colspan=2>Header</td><td>B</td></tr><tr><td>1</td><td>2</td><td>3</td></tr></table>'
        result = self.module._parse_html_table(html)
        self.assertIn('colspan=2', result)
        self.assertIn('>Header<', result)
        self.assertIn('<table>', result)
        self.assertIn('</table>', result)

    def test_wraps_first_non_empty_row_in_thead(self):
        html = '<table><tr><td>Header</td><td>Header 2</td></tr><tr><td>Data</td><td>Data 2</td></tr></table>'
        result = self.module._parse_html_table(html)
        self.assertIn('<thead>', result)
        self.assertIn('</thead>', result)
        self.assertIn('Header', result)
        self.assertIn('Data', result)

    def test_removes_all_empty_rows(self):
        html = '<table><tr><td>Header</td></tr><tr><td></td></tr><tr><td></td></tr><tr><td>Data</td></tr></table>'
        result = self.module._parse_html_table(html)
        self.assertIn('Header', result)
        self.assertIn('Data', result)
        self.assertIn('<thead>', result)
        # Header in <thead><tr>...</tr></thead>, Data in <tr>...</tr>
        self.assertIn('</thead>', result)
        self.assertNotIn('<td></td>', result)

    def test_removes_empty_rows_with_whitespace(self):
        html = '<table><tr><td>Header</td></tr><tr><td>   </td></tr><tr><td>	</td></tr><tr><td>Data</td></tr></table>'
        result = self.module._parse_html_table(html)
        self.assertIn('Header', result)
        self.assertIn('Data', result)

    def test_does_not_remove_header_even_if_empty(self):
        html = '<table><tr><td></td></tr><tr><td>Data</td></tr></table>'
        result = self.module._parse_html_table(html)
        self.assertIn('<thead>', result)
        self.assertIn('Data', result)

    def test_adds_nbsp_to_empty_cells(self):
        html = '<table><tr><td>Header</td><td></td></tr><tr><td>Data</td><td></td></tr></table>'
        result = self.module._parse_html_table(html)
        self.assertIn('&nbsp;', result)
        # Header cell should not get &nbsp; if it has content
        self.assertIn('>Header<', result)

    def test_preserves_header_row_content(self):
        html = '<table><tr><td>取引年月日</td><td>内容</td><td>報酬単価</td></tr><tr><td>2021/1/1</td><td>○○</td><td>5000</td></tr></table>'
        result = self.module._parse_html_table(html)
        self.assertIn('取引年月日', result)
        self.assertIn('内容', result)
        self.assertIn('報酬単価', result)
        self.assertIn('5000', result)

    def test_trims_outer_whitespace(self):
        html = '  \n <table><tr><td>A</td></tr></table>  \n'
        result = self.module._parse_html_table(html)
        self.assertTrue(result.startswith('<table>'))
        self.assertTrue(result.endswith('</table>'))

    def test_multiple_non_empty_rows_after_empty(self):
        html = '<table><tr><td>H1</td></tr><tr><td></td></tr><tr><td>D1</td></tr><tr><td>D2</td></tr></table>'
        result = self.module._parse_html_table(html)
        self.assertIn('H1', result)
        self.assertIn('D1', result)
        self.assertIn('D2', result)
        self.assertNotIn('<td></td>', result)

    def test_no_empty_rows_to_remove(self):
        html = '<table><tr><td>A</td></tr><tr><td>B</td></tr></table>'
        result = self.module._parse_html_table(html)
        self.assertIn('A', result)
        self.assertIn('B', result)

    def test_merges_empty_row_removal_and_nbsp(self):
        html = '<table><tr><td>H</td><td></td></tr><tr><td></td><td></td></tr><tr><td>D</td><td>V</td></tr></table>'
        result = self.module._parse_html_table(html)
        self.assertNotIn('<td></td>', result)  # Empty row removed
        self.assertIn('&nbsp;', result)  # Empty cell in H row gets nbsp


class ParseMarkdownTableTest(unittest.TestCase):
    """Tests for parse_markdown_table — Markdown pipe-style to HTML."""

    @classmethod
    def setUpClass(cls):
        cls.module = load_module()

    def test_parses_simple_table(self):
        lines = ['| Name | Value |', '|------|-------|', '| A    | 1     |']
        result = self.module.parse_markdown_table(lines)
        self.assertIn('<table>', result)
        self.assertIn('<th>Name</th>', result)
        self.assertIn('<th>Value</th>', result)
        self.assertIn('<td>A</td>', result)
        self.assertIn('<td>1</td>', result)
        self.assertIn('</table>', result)

    def test_handles_empty_input(self):
        self.assertEqual(self.module.parse_markdown_table([]), '')
        self.assertEqual(self.module.parse_markdown_table(None), '')


class ParseMarkdownStructureTest(unittest.TestCase):
    """Tests for parse_markdown_structure — full markdown structure parsing."""

    @classmethod
    def setUpClass(cls):
        cls.module = load_module()

    def test_extracts_html_table_from_markdown(self):
        markdown = 'Some text\n<table><tr><td>Col1</td><td>Col2</td></tr></table>\nMore text'
        result = self.module.parse_markdown_structure(markdown)
        self.assertGreaterEqual(len(result['tables']), 1)
        self.assertIn('Col1', result['tables'][0]['html'])

    def test_tables_have_required_keys(self):
        markdown = '<table><tr><td>A</td></tr></table>'
        result = self.module.parse_markdown_structure(markdown)
        table = result['tables'][0]
        for key in ('type', 'html', 'markdown', 'confidence'):
            self.assertIn(key, table)

    def test_text_blocks_exclude_html_table_content(self):
        markdown = 'Before\n<table><tr><td>Inside</td></tr></table>\nAfter'
        result = self.module.parse_markdown_structure(markdown)
        all_text = '\n'.join(
            b.get('content', '') for b in result['text_blocks'] if b.get('type') == 'text'
        )
        self.assertIn('Before', all_text)
        self.assertIn('After', all_text)
        # HTML table content should NOT appear in text-type blocks
        self.assertNotIn('Inside', all_text)

    def test_extracts_markdown_pipe_table(self):
        markdown = 'Text\n| A | B |\n|---|---|\n| 1 | 2 |\nMore'
        result = self.module.parse_markdown_structure(markdown)
        self.assertGreaterEqual(len(result['tables']), 1)

    def test_extracts_key_value_pairs(self):
        markdown = 'Key: Value'
        result = self.module.parse_markdown_structure(markdown)
        self.assertGreaterEqual(len(result['key_value_pairs']), 1)
        self.assertEqual(result['key_value_pairs'][0]['key'], 'Key')

    def test_returns_structured_data_shape(self):
        result = self.module.parse_markdown_structure('')
        for key in ('text_blocks', 'tables', 'key_value_pairs'):
            self.assertIn(key, result)
            self.assertIsInstance(result[key], list)


class BuildMarkdownAndHtmlTest(unittest.TestCase):
    """Tests for build_markdown_and_html — paddleocr-vl markdown/html assembly (#422)."""

    @classmethod
    def setUpClass(cls):
        cls.module = load_module()

    def _structured_data(self, text_blocks=None, tables=None):
        return {
            "text_blocks": text_blocks or [],
            "tables": tables or [],
        }

    def test_table_with_html_includes_heading_and_body(self):
        structured_data = self._structured_data(
            tables=[{"page": 0, "table_index": 0, "bbox": [], "html": "<table><tr><td>A</td></tr></table>"}]
        )
        markdown, html = self.module.build_markdown_and_html(structured_data)
        self.assertIn("### Table 0", markdown)
        self.assertIn("<table><tr><td>A</td></tr></table>", markdown)
        self.assertIn("<table><tr><td>A</td></tr></table>", html)

    def test_no_tables_produces_no_table_heading(self):
        structured_data = self._structured_data(tables=[])
        markdown, _ = self.module.build_markdown_and_html(structured_data)
        self.assertNotIn("### Table", markdown)

    def test_table_with_empty_html_produces_no_heading(self):
        structured_data = self._structured_data(
            tables=[{"page": 0, "table_index": 0, "bbox": [], "html": ""}]
        )
        markdown, _ = self.module.build_markdown_and_html(structured_data)
        self.assertNotIn("### Table", markdown)

    def test_text_blocks_output_unchanged(self):
        structured_data = self._structured_data(
            text_blocks=[{"type": "paragraph", "bbox": [], "content": "Hello"}]
        )
        markdown, html = self.module.build_markdown_and_html(structured_data)
        self.assertIn("## paragraph\n\nHello\n", markdown)
        self.assertIn("<div class='text-block' data-type='paragraph'><p>Hello</p></div>", html)


if __name__ == "__main__":
    unittest.main()
