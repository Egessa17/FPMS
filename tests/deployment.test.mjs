import test from 'node:test';
import assert from 'node:assert/strict';
import { deploy } from '../.github/deploy.mjs';

const sha = 'a'.repeat(40);
const env = { GITHUB_REF: 'refs/heads/main', CONFIRM_DEPLOY: 'true', GITHUB_REPOSITORY: 'owner/fpms', GITHUB_SHA: sha, GITHUB_TOKEN: 'synthetic-github', RENDER_API_KEY: 'synthetic-render', RENDER_SERVICE_ID: 'srv-test', DEMO_URL: 'https://demo.example.test' };
function fixture({ conclusion = 'success', autoDeploy = 'no', revision = sha, status = 'live' } = {}) {
    const calls = [];
    const fetcher = async (url, options = {}) => {
        calls.push({ url, ...options });
        let body;
        if (url.startsWith('https://api.github.com/')) body = { workflow_runs: [{ head_sha: sha, head_branch: 'main', run_number: 1, run_attempt: 1, status: 'completed', conclusion }] };
        else if (url.endsWith('/services/srv-test')) body = { autoDeploy, branch: 'main', repo: 'https://github.com/owner/fpms' };
        else if (options.method === 'POST') body = { id: 'dep-test' };
        else if (url.endsWith('/deploys/dep-test')) body = { status, commit: { id: sha } };
        else if (url.endsWith('/deployment-status')) body = { revision };
        else if (url.endsWith('/api/v1/health')) body = { data: { status: 'ok', database: 'connected' } };
        else if (url === env.DEMO_URL) return new Response('<div id="root"></div>');
        else throw new Error('Unexpected outbound request');
        return new Response(JSON.stringify(body), { status: 200 });
    };
    return { calls, fetcher };
}

test('manual deployment submits only the successful CI commit and verifies the public revision', async () => {
    const { calls, fetcher } = fixture();
    await deploy(env, fetcher, async () => {}, () => {});
    const mutation = calls.filter(call => call.method === 'POST');
    assert.equal(mutation.length, 1);
    assert.equal(JSON.parse(mutation[0].body).commitId, sha);
    assert.equal(calls.filter(call => call.url.startsWith(env.DEMO_URL)).some(call => call.headers?.Authorization), false);
});

test('failed CI or enabled automatic deployment prevents any deployment request', async () => {
    for (const options of [{ conclusion: 'failure' }, { autoDeploy: 'yes' }]) {
        const { calls, fetcher } = fixture(options);
        await assert.rejects(deploy(env, fetcher, async () => {}, () => {}));
        assert.equal(calls.some(call => call.method === 'POST'), false);
    }
});

test('unconfirmed or non-main runs fail before contacting any service', async () => {
    for (const overrides of [{ CONFIRM_DEPLOY: 'false' }, { GITHUB_REF: 'refs/heads/feature' }]) {
        const { calls, fetcher } = fixture();
        await assert.rejects(deploy({ ...env, ...overrides }, fetcher));
        assert.equal(calls.length, 0);
    }
});

test('a failed deployment or stale public revision cannot be reported as success', async () => {
    for (const options of [{ status: 'build_failed' }, { revision: 'b'.repeat(40) }]) {
        const { fetcher } = fixture(options);
        await assert.rejects(deploy(env, fetcher, async () => {}, () => {}));
    }
});
