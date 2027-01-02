import { criterionRows, outtakeChecks } from '../outtake-checks.mjs';
import { requireReader, requireValue } from '../validation.mjs';
export function validate(fixture) {
  requireValue(fixture.skill === 'bb-workflow/references/outtake.md', 'Outtake profile requires the outtake reference');
  requireReader(fixture.input);
}
export const checkOutput = (fixture, output) =>
  outtakeChecks(output, { state: fixture.input.state, reader: fixture.input.reader,
    rows: fixture.input.state === 'working' ? criterionRows(fixture.input) : undefined });
