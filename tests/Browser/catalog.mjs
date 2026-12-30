import { readFileSync } from 'node:fs';
import { createServer } from 'node:http';

function fixture(name) {
    return JSON.parse(readFileSync('/tests/Fixtures/' + name + '.json', 'utf8'), (key, value) =>
        key === 'videos' ? { results: [] } : key.endsWith('_path') ? null : value,
    );
}
function answer(path) {
    const tmdb = path.replace(/^\/api\.themoviedb\.org\/3/, '');
    if (tmdb === '/search/multi' || tmdb === '/search/tv') return fixture('tmdb/search');
    if (tmdb === '/tv/1399')
        return { ...fixture('tmdb/tv'), ...Object.fromEntries([0, 1, 2].map((n) => ['season/' + n, fixture('tmdb/season' + (n === 1 ? '' : n))])) };
    if (/^\/tv\/1399\/season\/[012]$/.test(tmdb)) return fixture('tmdb/season' + (tmdb.endsWith('1') ? '' : tmdb.at(-1)));
    if (/^\/tv\/1399(\/season\/[012])?\/watch\/providers$/.test(tmdb)) return { results: {} };
    if (tmdb === '/movie/603') return fixture('tmdb/movie');
    if (/^\/certification\/(movie|tv)\/list$/.test(tmdb)) return { certifications: {} };
    if (/^\/configuration\/(countries|languages)$/.test(tmdb)) return [];
    if (/^\/(watch\/providers\/(regions|tv|movie)|trending\/(tv|movie)\/week)$/.test(tmdb)) return { results: [] };
    if (path === '/api.simkl.com/oauth2/device')
        return { device_code: 'dev-123', user_code: 'BDWP-HQPK', verification_uri: 'https://simkl.com/pin', expires_in: 900, interval: 5 };
    if (path === '/id.twitch.tv/oauth2/token') return { access_token: 'testing', expires_in: 500000 };
    if (/^\/api.igdb.com\/v4\/(languages|platforms|game_modes|player_perspectives)$/.test(path)) return [];
}
export function catalog(errors) {
    return createServer((req, res) => {
        const path = new URL(req.url, 'http://localhost').pathname;
        req.resume();
        const data = answer(path);
        if (data === undefined) {
            errors.push('Unexpected fixture ' + path);
            res.writeHead(404);
        } else res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify(data ?? {}));
    }).listen(9091, '127.0.0.1');
}
