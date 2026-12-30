// Cinquante personnes ont la page ouverte, puis commandent au même moment. Lancé par tests/verifier-charge.sh.
import http from 'k6/http';
import exec from 'k6/execution';
import { Counter, Trend } from 'k6/metrics';

const PEOPLE = 50;
const placed = new Counter('commandes');
const others = new Counter('autres');
const broken = new Counter('erreurs_5xx');
const started = new Trend('departs', true);
const answered = new Trend('reponses', true);

// Le conteneur appelle « orders », mais demande l'adresse que le navigateur voit : la boutique n'accepte qu'elle.
const site = __ENV.SITE;
const headers = { Origin: site, Host: site.replace('http://', '') };

export const options = {
    scenarios: { commandes: { executor: 'per-vu-iterations', vus: PEOPLE, iterations: 1, maxDuration: '45s' } },
    thresholds: {
        commandes: [`count==${PEOPLE}`],
        autres: ['count==0'],
        erreurs_5xx: ['count==0'],
        // Tous dans la même seconde : étalées, les commandes passeraient sans se gêner et ne prouveraient rien.
        departs: ['max<1000'],
    },
};

// Avant la salve : elle ne contient ainsi que des commandes.
export function setup() {
    const forms = Array.from({ length: PEOPLE }, () => {
        const page = http.get('http://orders:8080/', { headers }).html();

        return page.find('input[name="form_id"]').attr('value');
    });
    if (forms.some((form) => !form) || new Set(forms).size !== PEOPLE) {
        throw new Error('deux personnes ont le même formulaire, ou aucun');
    }

    return { forms, ready: Date.now() };
}

export default function ({ forms, ready }) {
    const person = exec.vu.idInTest;
    const fields = { _token: 'csrf-token', form_id: forms[person - 1], 'quantities[BOITE]': '1', email: `camille.${person}@exemple.fr` };
    started.add(Date.now() - ready);
    const response = http.post('http://orders:8080/commander', fields, { headers, redirects: 0 });
    answered.add(response.timings.duration);
    if (response.status >= 500 || response.status === 0) {
        broken.add(1);
    }
    const accepted = response.status === 303 && /\/commande\/C-[0-9A-Z]{16}$/.test(response.headers.Location ?? '');
    (accepted ? placed : others).add(1);
}

export function handleSummary({ metrics }) {
    const count = (name) => metrics[name]?.values.count ?? 0;
    const departures = metrics.departs?.values ?? { min: 0, max: 0 };

    return {
        stdout: `${count('commandes')} commandes acceptées (303), ${count('autres')} autre réponse, ${count('erreurs_5xx')} erreur 5xx ; départs en ${Math.round(departures.max - departures.min)} ms, réponse la plus lente en ${Math.round(metrics.reponses?.values.max ?? 0)} ms\n`,
    };
}
