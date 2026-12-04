import { readFileSync } from 'fs';
import { join } from 'path';

/**
 * A stylesheet in assets/css, as text.
 *
 * @param file The file name, e.g. 'common.css'.
 */
export const readCss = (file: string): string =>
	readFileSync(join(__dirname, '../../../assets/css', file), 'utf8');

/**
 * Every rule of a stylesheet, comments left out: its selectors, each trimmed,
 * and its declarations joined by single spaces.
 *
 * @param css The stylesheet.
 */
export const rulesOf = (css: string): { selectors: string[]; body: string }[] =>
	Array.from(
		css.replace(/\/\*[\s\S]*?\*\//g, '').matchAll(/([^{}]+)\{([^}]*)\}/g)
	).map(([, selectors, body]) => ({
		selectors: selectors.trim().split(/\s*,\s*/),
		body: body.replace(/\s+/g, ' ').trim(),
	}));

/**
 * The declarations of the rule whose selector list is exactly this, joined by
 * single spaces; empty when there is no such rule.
 *
 * @param css      The stylesheet.
 * @param selector The rule's selector list, selectors joined by ", ".
 */
export const ruleBody = (css: string, selector: string): string =>
	rulesOf(css).find((rule) => rule.selectors.join(', ') === selector)?.body ??
	'';
