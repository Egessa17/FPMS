import { pathToFileURL } from 'node:url';

export async function deploy(env, fetcher = fetch, pause = ms => new Promise(resolve => setTimeout(resolve, ms)), log = console.log) {
    const { GITHUB_REPOSITORY: repo, GITHUB_SHA: sha, GITHUB_TOKEN: githubToken, RENDER_API_KEY: renderKey, RENDER_SERVICE_ID: service, DEMO_URL: demoUrl } = env;
    if (env.GITHUB_REF !== 'refs/heads/main' || env.CONFIRM_DEPLOY !== 'true') throw new Error('Select main and explicitly confirm deployment.');
    if (!/^[a-f0-9]{40}$/.test(sha || '') || !/^[\w.-]+\/[\w.-]+$/.test(repo || '') || !/^srv-[a-z0-9]+$/.test(service || '') || !githubToken || !renderKey) throw new Error('Missing or invalid deployment configuration.');
    const origin = new URL(demoUrl);
    if (origin.protocol !== 'https:' || origin.username || origin.password || origin.pathname !== '/' || origin.search || origin.hash) throw new Error('DEMO_URL must be an HTTPS origin.');
    async function json(url, token, options = {}) {
        const response = await fetcher(url, { ...options, headers: { Accept: 'application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}), ...(options.body ? { 'Content-Type': 'application/json' } : {}) }, signal: AbortSignal.timeout(30000), redirect: 'error' });
        if (!response.ok) throw new Error(`Deployment API request failed (${response.status}).`);
        return response.json();
    }
    const runs = await json(`https://api.github.com/repos/${repo}/actions/workflows/ci.yml/runs?head_sha=${sha}&event=push&per_page=100`, githubToken);
    const latest = runs.workflow_runs?.filter(run => run.head_sha === sha && run.head_branch === 'main').sort((a, b) => b.run_number - a.run_number || b.run_attempt - a.run_attempt)[0];
    if (!latest || latest.status !== 'completed' || latest.conclusion !== 'success') throw new Error('The latest CI run for this exact main commit must pass first.');
    const base = `https://api.render.com/v1/services/${service}`;
    const settings = await json(base, renderKey);
    if (settings.autoDeploy !== 'no') throw new Error('Turn Render Auto-Deploy OFF before using manual deployment.');
    if (settings.branch !== 'main' || settings.repo?.replace(/\.git$/, '').toLowerCase() !== `https://github.com/${repo}`.toLowerCase()) throw new Error('The Render service must target this repository and main branch.');
    const started = await json(`${base}/deploys`, renderKey, { method: 'POST', body: JSON.stringify({ commitId: sha, clearCache: 'do_not_clear' }) });
    if (!/^dep-[a-z0-9]+$/.test(started.id || '')) throw new Error('Render did not return a valid deployment ID.');
    log(`Deployment ${started.id} requested for ${sha}.`);
    for (let attempt = 0; attempt < 180; attempt++) {
        const state = await json(`${base}/deploys/${started.id}`, renderKey);
        if (['build_failed', 'update_failed', 'pre_deploy_failed', 'canceled', 'deactivated'].includes(state.status)) throw new Error(`Render deployment ended: ${state.status}.`);
        if (state.status === 'live') {
            if (state.commit?.id !== sha) throw new Error('Render reports a different deployed commit.');
            const release = await json(`${origin.origin}/deployment-status`, null);
            if (release.revision !== sha) throw new Error('The public URL is not serving the requested commit.');
            const health = await json(`${origin.origin}/api/v1/health`, null);
            if (health.data?.status !== 'ok' || health.data?.database !== 'connected') throw new Error('Public database health check failed.');
            const page = await fetcher(origin.origin, { signal: AbortSignal.timeout(30000), redirect: 'error' });
            if (!page.ok || !(await page.text()).includes('id="root"')) throw new Error('Public frontend check failed.');
            log('Deployment verified: exact commit, frontend and database connectivity. Login/OTP still needs a human smoke check.');
            return;
        }
        await pause(15000);
    }
    throw new Error('Deployment verification timed out; check Render before trying again.');
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    deploy(process.env).catch(error => { console.error(error.message); process.exitCode = 1; });
}
