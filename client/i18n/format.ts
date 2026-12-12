import format from "@tannin/sprintf";

declare const sourceText: unique symbol;

/** Carries the source literal so formatting can check its placeholder types. */
export type LocalizedText<Text extends string> = string & {
	readonly [sourceText]: Text;
};

type FormatArguments<Text extends string> = Text extends string
	? Parameters<typeof format<Text>>[1]
	: never;

export function sprintf<Text extends string>(
	template: Text | LocalizedText<Text>,
	...args: FormatArguments<Text>
): LocalizedText<Text>;
export function sprintf<Text extends string>(
	template: Text | LocalizedText<Text>,
	args: FormatArguments<Text>
): LocalizedText<Text>;
export function sprintf<Text extends string>(
	template: Text | LocalizedText<Text>,
	...args: FormatArguments<Text>
): LocalizedText<Text> {
	return format(template, ...args) as LocalizedText<Text>;
}
