# MailPoet abilities

`AbilitiesRegistrar` registers the abilities of the `mailpoet` category. Add a new one to `ABILITY_NAMES` and to the annotation test in `tests/integration/Abilities/AbilitiesRegistrarTest.php`.

## Keep the contract

Agents, MCP clients and the WordPress.com list of reviewed abilities depend on an ability's name, input schema, annotations and error codes. Change them for an existing ability only when the task asks for it, and state the BC impact in the PR.

- Add a new input as optional, with a default that keeps the current behavior.
- Add output fields; don't rename or remove them.
- Name error codes `mailpoet_<reason>`.
- Keep the description at most 500 characters. MCP clients load every description into the model's context.

## Set the annotations by what a call changes

Use `AbilitiesRegistrar::getReadOnlyMeta()` for an ability that does not write, and `getWriteMeta()` for one that does. Pass `true` to `getWriteMeta()` when a call can overwrite or delete existing data, as `mailpoet/update-newsletter-draft` does.
