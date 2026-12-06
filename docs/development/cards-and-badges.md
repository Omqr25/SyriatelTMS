# Cards and status badges

Import these primitives from `frontend/main/src/components/ui`. Use the existing neutral surface, spacing, and semantic colors.

```jsx
<Card as="article">
  <CardHeader title={title} icon={<CardIcon icon={Layers3} />} actions={menu}>
    {metadata}
  </CardHeader>
  <CardBody>{description}</CardBody>
  <CardFooter>{actions}</CardFooter>
</Card>

<StatCard as={Link} to={destination} interactive label={label} value={count} icon={Users} />
<StatusBadge domain="task" status={task.status}>{translatedStatus}</StatusBadge>
```

- `Card` supports `as`, `padded`, `interactive`, and `className`, plus props forwarded to the root element. Opt into interactive styling for card links that navigate. Keep buttons and menus outside card links.
- `CardHeader` accepts `title`, `titleAs` (defaults to heading level 3), `icon`, child metadata, and `actions`. Add `CardBody` and `CardFooter` when needed. `CardIcon` accepts a Lucide `icon`, a `size` in pixels, and `tone="brand"` or `tone="neutral"`.
- Use the `grid` class from `Card.module.css` for responsive tracks with a four-column cap. Add `twoColumns` for a two-column cap and `stats` for equal-height metric tiles. Supply `--card-min` for content that needs wider tracks.
- `StatCard` takes `label`, `value`, and `icon` plus Card props. `TaskCard` takes `title`, `description`, `deadline`, `attachmentCount`, `attachmentLabel`, `status`, and `statusLabel`. Use its children for additional metadata and its `footer` prop for additional inline indicators. Callers own routing, permissions, formatting, and status calculations.
- `StatusBadge` takes a `domain`, raw `status`, and a localized label as children. A `tone` override supports contextual labels. Keep mappings in `StatusBadge.jsx`. Use `Badge` for audience, count, and other non-status labels that use the compact design.
- `OverflowMenu` takes a localized accessible `label`, optional `disabled`, and actions with `label`, `icon`, `run`, optional `destructive`, and an optional disabled `reason`. Keep permissions and confirmation handlers in the caller.
