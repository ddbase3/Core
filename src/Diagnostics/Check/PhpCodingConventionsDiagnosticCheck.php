<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of BASE3 Framework.
 *
 * BASE3 Framework is a lightweight, modular PHP framework for scalable
 * and maintainable web applications. Built for extensibility,
 * performance, and modern development, it can run standalone or
 * integrate as a subsystem within a host system.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://www.gnu.org/licenses/gpl-3.0.en.html
 *
 * https://base3.de
 * https://github.com/ddbase3/Base3Framework
 **********************************************************************/

namespace Base3\Core\Diagnostics\Check;

use Base3\CoreFoundation\Diagnostics\Base\AbstractSourceDiagnosticCheck;
use Base3\CoreFoundation\Diagnostics\Dto\DiagnosticCheckResult;
use Base3\CoreFoundation\Diagnostics\Inspection\ModuleSourceInventory;
use Base3\Core\Diagnostics\Scope\InstallationDiagnosticScope;

/**
 * Checks first-party PHP formatting and formal interface documentation.
 */
final class PhpCodingConventionsDiagnosticCheck extends AbstractSourceDiagnosticCheck {

	public static function getName(): string {
		return 'phpcodingconventionsdiagnosticcheck';
	}

	public function getScope(): string {
		return InstallationDiagnosticScope::getName();
	}

	public function run(): DiagnosticCheckResult {
		$inventory = $this->inventory();
		$roots = $inventory->roots();
		$failures = $roots['errors'];
		$warnings = $roots['coverage'] ? [] : ['Module discovery is incomplete.'];
		$inspected = 0;
		foreach ($roots['roots'] as $root) {
			foreach ($this->phpFiles($root, $failures, $warnings, $roots['roots']) as $file) {
				$inspected++;
				$source = file_get_contents($file);
				$location = ModuleSourceInventory::relativeFile($root, $file);
				if ($source === false) {
					$failures[] = $location . ': unreadable PHP source';
					continue;
				}
				foreach ($this->inspect($source) as $finding) $failures[] = $location . ':' . $finding;
			}
		}
		return $this->report($failures, $warnings, $inspected);
	}

	/* Private methods */

	private function inspect(string $source): array {
		$findings = [];
		$add = static function (int $line, string $rule) use (&$findings): void {
			$findings[] = $line . ': [' . $rule . ']';
		};
		if (str_starts_with($source, "\xEF\xBB\xBF")) $add(1, 'utf8-bom');
		if (!preg_match('//u', $source)) $add(1, 'invalid-utf8');
		if (str_contains($source, "\r")) $add(1, 'non-lf-line-ending');
		if (!str_ends_with($source, "\n") || str_ends_with($source, "\n\n")) $add(1, 'file-end-newline');
		try {
			$raw = token_get_all($source, TOKEN_PARSE);
		} catch (\ParseError $error) {
			$add($error->getLine(), 'php-parse-error');
			return $findings;
		}
		$tokens = [];
		$protected = [];
		$line = 1;
		$offset = 0;
		foreach ($raw as $token) {
			$id = is_array($token) ? $token[0] : null;
			$text = is_array($token) ? $token[1] : $token;
			$end = $line + substr_count($text, "\n");
			if (in_array($id, [T_INLINE_HTML, T_ENCAPSED_AND_WHITESPACE, T_START_HEREDOC, T_END_HEREDOC], true)
				|| ($id === T_CONSTANT_ENCAPSED_STRING && $end > $line)) {
				for ($n = $line; $n <= $end; $n++) $protected[$n] = true;
			}
			if ($id !== T_WHITESPACE) $tokens[] = [$id, $text, $line, $end, $offset];
			$line = $end;
			$offset += strlen($text);
		}
		$lines = explode("\n", $source);
		$blank = false;
		foreach ($lines as $index => $text) {
			$n = $index + 1;
			if (isset($protected[$n])) continue;
			if (preg_match('/^\t* +[^ *\t]/', $text)) $add($n, 'tab-indentation');
			if (preg_match('/[ \t]+$/', $text)) $add($n, 'trailing-whitespace');
			$width = 0;
			foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
				$width += $char === "\t" ? 8 - $width % 8 : 1;
			}
			if ($width > 120) $add($n, 'line-length');
			if ($text === '' && $blank && $index < count($lines) - 1) $add($n, 'multiple-blank-lines');
			$blank = $text === '';
		}
		$stack = [];
		$pending = null;
		$lastMethod = [];
		$statement = [];
		$doc = null;
		$paren = 0;
		$bracket = 0;
		foreach ($tokens as $i => [$id, $text, $line, $end, $offset]) {
			$prev = $tokens[$i - 1] ?? [null, '', 0, 0];
			$next = $tokens[$i + 1] ?? [null, '', 0, 0];
			if ($id === T_DOC_COMMENT) {
				$this->checkDocLayout($text, $line, $lines, $add);
				$doc = [$text, $line, $end];
				continue;
			}
			if ($id === T_COMMENT) continue;
			if (in_array($id, [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true) && $prev[0] !== T_DOUBLE_COLON) {
				$pending = $id === T_INTERFACE ? 'interface' : 'class';
				if ($id === T_INTERFACE && $doc === null) $add($line, 'interface-doc');
				$doc = null;
			}
			if ($id === T_FUNCTION && ($next[0] === T_STRING || ($next[1] === '&' && ($tokens[$i + 2][0] ?? null) === T_STRING))) {
				$owner = end($stack);
				if (in_array($owner[0] ?? null, ['class', 'interface'], true)) {
					$depth = count($stack);
					$start = $doc[1] ?? $line;
					if (isset($lastMethod[$depth]) && $start <= $lastMethod[$depth] + 1) $add($line, 'method-separation');
					$pending = 'method';
					if ($owner[0] === 'interface') {
						$this->checkContract($tokens, $i, $doc[0] ?? '', $add);
					}
					$doc = null;
				}
			}
			if ($text === '(') $paren++;
			if ($text === ')') $paren--;
			if ($text === '[' || $id === T_ATTRIBUTE) $bracket++;
			if ($text === ']') $bracket--;
			if ($text === '{' || in_array($id, [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
				$kind = $pending ?? 'block';
				if ($pending !== null && $prev[3] !== $line) $add($line, 'opening-brace-layout');
				if ($kind === 'method' && $next[1] !== '}' && $next[2] === $line) $add($line, 'method-body-layout');
				if (in_array($kind, ['class', 'interface'], true) && $next[1] !== '}' && $next[2] !== $line + 2) $add($line, 'class-opening-spacing');
				$stack[] = [$kind, $line];
				$pending = null;
			}
			if ($text === '}') {
				$block = array_pop($stack);
				if (($block[0] ?? '') === 'method') {
					$lastMethod[count($stack)] = $line;
					if ($prev[1] !== '{' && $prev[3] === $line) $add($line, 'method-closing-layout');
					if ($prev[1] === '{' && $block[1] !== $line) $add($line, 'empty-method-layout');
				}
				if (in_array($block[0] ?? '', ['class', 'interface'], true)) {
					if ($prev[1] === '}' && $prev[3] < $line - 1) $add($line, 'class-closing-spacing');
					unset($lastMethod[count($stack) + 1]);
				}
			}
			if ($text === ';' && $paren === 0 && $bracket === 0) {
				if (isset($statement[$line])) $add($line, 'multiple-statements');
				$statement[$line] = true;
				if ($pending === 'method') {
					$lastMethod[count($stack)] = $line;
					$pending = null;
				}
				$doc = null;
			}
			if (!($text === '=' && $prev[1] === 'strict_types') && in_array($text, ['=', '===', '!==', '==', '!=', '>=', '<=', '&&', '||', '=>', '.', '??'], true)) {
				$before = $offset > 0 ? $source[$offset - 1] : '';
				$after = $source[$offset + strlen($text)] ?? '';
				if (!ctype_space($before) || !ctype_space($after)) $add($line, 'operator-spacing');
			}
			if ($text === ',' && !ctype_space($source[$offset + 1] ?? '') && !in_array($next[1], [']', ')', '}'], true)) {
				$add($line, 'comma-spacing');
			}
			if ($id === T_ARRAY && $next[1] === '(') $add($line, 'legacy-array-syntax');
		}
		$this->checkListLayout($tokens, $lines, $add);
		return array_values(array_unique($findings));
	}


	private function checkDocLayout(string $text, int $line, array $lines, callable $add): void {
		$parts = explode("\n", $text);
		$indent = $this->lineIndent($lines[$line - 1]);
		if ($parts[0] !== '/**' || end($parts) !== $indent . ' */') {
			$add($line, 'phpdoc-delimiters');
		}
		foreach (array_slice($parts, 1, -1) as $index => $part) {
			if ($part !== $indent . ' *' && !str_starts_with($part, $indent . ' * ')) {
				$add($line + $index + 1, 'phpdoc-indentation');
			}
		}
	}

	private function lineIndent(string $line): string {
		return substr($line, 0, strspn($line, "\t"));
	}

	private function checkListLayout(array $tokens, array $lines, callable $add): void {
		$stack = [];
		foreach ($tokens as $i => [$id, $text, $line, $end]) {
			if (in_array($id, [T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML], true)) continue;
			$prev = $tokens[$i - 1] ?? [null, '', 0, 0];
			if (in_array($text, ['[', '(', '{'], true) || $id === T_ATTRIBUTE
				|| in_array($id, [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
				$kind = '';
				if ($text === '[' && $id !== T_ATTRIBUTE) {
					$index = in_array($prev[0], [T_VARIABLE, T_STRING, T_CONSTANT_ENCAPSED_STRING,
						T_NUM_STRING, T_LNUMBER, T_DNUMBER], true) || in_array($prev[1], [']', ')', '}'], true);
					if (!$index) $kind = 'array';
				}
				if ($text === '(' && (in_array($prev[0], [T_STRING, T_NAME_QUALIFIED,
					T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_VARIABLE, T_FUNCTION, T_FN], true)
					|| in_array($prev[1], [')', ']'], true))) $kind = 'parameter-list';
				if ($stack !== []) {
					$top = count($stack) - 1;
					$stack[$top]['items'][] = $i;
				}
				$stack[] = ['kind' => $kind, 'open' => $i, 'items' => []];
				continue;
			}
			if (in_array($text, [']', ')', '}'], true)) {
				$frame = array_pop($stack);
				if ($frame && $frame['kind'] !== '' && $tokens[$frame['open']][2] !== $line) {
					$this->checkMultilineList($frame, $i, $tokens, $lines, $add);
				}
				if ($stack !== []) $stack[count($stack) - 1]['items'][] = $i;
				continue;
			}
			if ($stack !== []) $stack[count($stack) - 1]['items'][] = $i;
		}
	}

	private function checkMultilineList(array $frame, int $close, array $tokens, array $lines, callable $add): void {
		$kind = $frame['kind'];
		$openLine = $tokens[$frame['open']][2];
		$closeLine = $tokens[$close][2];
		$indent = $this->lineIndent($lines[$openLine - 1]);
		$expected = $indent . "\t";
		$prefix = substr($lines[$closeLine - 1], 0, strspn($lines[$closeLine - 1], "\t "));
		if ($prefix !== $indent || !str_starts_with(substr($lines[$closeLine - 1], strlen($prefix)), $tokens[$close][1])) {
			$add($closeLine, $kind . '-closing-layout');
		}
		$start = true;
		$previous = $tokens[$frame['open']];
		foreach ($frame['items'] as $index) {
			[$id, $text, $line, $end] = $tokens[$index];
			if ($start) {
				if ($line <= $previous[3] || $this->lineIndent($lines[$line - 1]) !== $expected) {
					$add($line, $kind . '-entry-layout');
				}
				$start = false;
			}
			if ($text === '=>' && $line !== $previous[3]) $add($line, $kind . '-key-layout');
			if ($text === ',') $start = true;
			$previous = $tokens[$index];
		}
	}

	private function checkContract(array $tokens, int $index, string $doc, callable $add): void {
		$line = $tokens[$index][2];
		if ($doc === '') {
			$add($line, 'interface-method-doc');
			return;
		}
		if (!preg_match('/@return\s+\S+\s+[^\s*]/', $doc)) $add($line, 'interface-return-doc');
		$depth = 0;
		foreach (array_slice($tokens, $index + 1) as [$id, $text]) {
			if ($text === '(') $depth++;
			if ($text === ')' && --$depth === 0) break;
			if ($id === T_VARIABLE && $depth === 1 && !preg_match('/@param\s+[^\n]+?\s+' . preg_quote($text, '/') . '\b/', $doc)) {
				$add($line, 'interface-param-doc');
			}
		}
	}
}
