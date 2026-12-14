export function meetsPasswordPolicy(value) {
  return [...value].length >= 12 && /\p{L}/u.test(value) && /\p{N}/u.test(value)
    && new TextEncoder().encode(value).length <= 72;
}
