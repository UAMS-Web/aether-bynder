import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { parse } from 'yaml'

// publish-wiki.yml runs the `github-wiki` skill's currency check before it replaces the wiki
// (UAMS-Web/statamic-addon-template#134). The pieces that would silently stop it are the step
// moving after the publish step, the checkout losing the tags, the release name leaving `env`,
// and the condition skipping an add-on as well as the template.
const WORKFLOW = parse(readFileSync(join(import.meta.dirname, '..', '.github', 'workflows', 'publish-wiki.yml'), 'utf8'))
const STEPS = WORKFLOW.jobs.publish.steps
const check = STEPS.findIndex((step) => step.run?.includes('check-wiki-current.mjs'))
const publish = STEPS.findIndex((step) => step.uses?.startsWith('Andrew-Chen-Wang/github-wiki-action@'))

describe('the wiki publish job', () => {
    it('checks the pages before it publishes them', () => {
        expect(check).toBeGreaterThan(-1)
        expect(publish).toBeGreaterThan(check)
    })

    it('fetches the tags the check compares against', () => {
        const checkout = STEPS.find((step) => step.uses?.startsWith('actions/checkout@'))

        expect(checkout.with['fetch-depth']).toBe(0)
    })

    it('requires a release and passes its name through env, never into the script', () => {
        expect(STEPS[check].env).toEqual({ RELEASE: '${{ github.event.release.tag_name }}' })
        expect(STEPS[check].run).toBe(
            'node .claude/skills/github-wiki/scripts/check-wiki-current.mjs --require-release --release "$RELEASE"',
        )
    })

    it('skips the check in a template repository only', () => {
        expect(STEPS[check].if).toBe('${{ !github.event.repository.is_template }}')
    })

    it('does not let a failed check reach the publish step', () => {
        expect(STEPS[check]['continue-on-error']).toBeUndefined()
        expect(STEPS[publish].if).toBeUndefined()
    })
})
