<script setup>
import Icon from '@/Components/Icon.vue';
import InputError from '@/Components/InputError.vue';
import { computed } from 'vue';
import { formatDate } from '@/utils/statut.js';
import { VERDICTS, conditionsAnalyse, verdictAnalyse } from '@/utils/analyse.js';

// Dernière étape : récapitulatif du dossier, avec un lien « Modifier » par partie,
// puis « V. Engagement du demandeur » (pièce d'identité, acceptation et signature par le nom complet,
// renouvelées à chaque envoi).
// Lors d'un complément, le demandeur peut aussi écrire au validateur.
const props = defineProps({
    form: { type: Object, required: true },
    // Compte connecté : name, email
    demandeur: { type: Object, required: true },
    engagements: { type: Array, required: true },
    typeProjet: { type: Object, default: null },
    site: { type: Object, default: null },
    // État du calendrier sur les dates choisies : aucun (pas de dates), ouvert, sensible ou bloquant
    calendrier: { type: String, required: true },
    // Analyse automatique du séjour en cours de saisie ({ verdict, bloquant, contraintes }), null tant qu'elle n'est pas faite
    analyse: { type: Object, default: null },
    // Pièces exigées par le type, avec le fichier choisi (fichier), déjà envoyé (existant) ou repris d'un autre dossier (reprise)
    pieces: { type: Array, required: true },
    aCompleter: { type: Boolean, default: false },
    today: { type: String, required: true },
});

defineEmits(['modifier']);

const joursSejour = computed(() => (props.form.date_debut && props.form.date_fin && props.form.date_fin >= props.form.date_debut
    ? Math.round((new Date(props.form.date_fin) - new Date(props.form.date_debut)) / 86400000) + 1
    : null));
const coordonnees = computed(() => [props.form.fonction, props.form.adresse, props.form.telephone].filter(Boolean).join(' · '));

const TONS = { compatible: 'ok', conditions: 'warn', conflit: 'block' };
const verdict = computed(() => (props.analyse ? verdictAnalyse(props.analyse.contraintes) : null));
const nbConditions = computed(() => conditionsAnalyse(props.analyse?.contraintes).length);
</script>

<template>
    <p class="hint">Vérifiez votre dossier, puis signez l'engagement pour l'envoyer. Chaque partie peut encore être modifiée.</p>
    <dl class="recap">
        <div class="recap__bloc">
            <dt>I. Demandeur <button type="button" class="recap__edit" @click="$emit('modifier', 'demandeur')">Modifier</button></dt>
            <dd><strong>{{ demandeur.name }}</strong> · {{ form.organisation || '—' }}</dd>
            <dd class="recap__sub">{{ coordonnees || '—' }} · {{ demandeur.email }}</dd>
        </div>
        <div class="recap__bloc">
            <dt>II. Projet <button type="button" class="recap__edit" @click="$emit('modifier', 'projet')">Modifier</button></dt>
            <dd><strong>{{ form.titre || '—' }}</strong></dd>
            <dd class="recap__sub">
                {{ typeProjet?.libelle ?? '—' }}<template v-if="typeProjet?.precision_requise && form.type_precision"> ({{ form.type_precision }})</template>
            </dd>
            <dd class="recap__texte"><em>Résumé du projet :</em> {{ form.description || '—' }}</dd>
            <dd class="recap__texte"><em>Objectifs :</em> {{ form.objectifs || '—' }}</dd>
            <dd v-if="form.clarification" class="recap__texte"><em>Clarification :</em> {{ form.clarification }}</dd>
            <!-- AJOUT RAPIDE : nouveau champ repris dans le récapitulatif avant l'envoi
            <dd class="recap__texte"><em>Matériel :</em> {{ form.materiel || '—' }}</dd>
            -->
        </div>
        <div class="recap__bloc">
            <dt>Aire protégée et période <button type="button" class="recap__edit" @click="$emit('modifier', 'aire')">Modifier</button></dt>
            <dd><strong>{{ site?.nom ?? '—' }}</strong></dd>
            <dd v-if="form.date_arrivee">Arrivée sur le terrain le <span class="mono">{{ formatDate(form.date_arrivee) }}</span></dd>
            <dd>
                Activités <span class="mono">{{ formatDate(form.date_debut) }} → {{ formatDate(form.date_fin) }}</span>
                <template v-if="joursSejour"> · {{ joursSejour }} jour{{ joursSejour > 1 ? 's' : '' }}</template>
                · {{ form.equipe_nombre }} personne{{ form.equipe_nombre > 1 ? 's' : '' }}
            </dd>
            <template v-if="calendrier === 'bloquant'">
                <dd class="recap__res recap__res--block"><Icon name="prohibit" />Période d'interdiction sur ces dates : votre demande sera transmise à Fanamby comme demande de dérogation.</dd>
                <dd class="recap__texte"><em>Justification :</em> {{ form.derogation_motif || '—' }}</dd>
            </template>
            <dd v-else-if="verdict" class="recap__res" :class="`recap__res--${TONS[verdict]}`">
                <Icon :name="VERDICTS[verdict].icone" />
                <span>Analyse : {{ VERDICTS[verdict].label.toLowerCase() }}<template v-if="nbConditions">, {{ nbConditions }} condition{{ nbConditions > 1 ? 's' : '' }} proposée{{ nbConditions > 1 ? 's' : '' }} (détail dans la colonne de droite)</template>.</span>
            </dd>
            <dd v-else-if="calendrier === 'sensible'" class="recap__res recap__res--warn"><Icon name="warning" />Période sensible sur ces dates : la demande sera signalée au validateur.</dd>
            <dd v-else-if="calendrier === 'ouvert'" class="recap__res recap__res--ok"><Icon name="check-circle" />Aucune période sensible sur ces dates.</dd>
        </div>
        <div v-if="pieces.length" class="recap__bloc">
            <dt>Pièces jointes <button type="button" class="recap__edit" @click="$emit('modifier', 'pieces')">Modifier</button></dt>
            <dd>
                <ul class="recap__pieces">
                    <li v-for="p in pieces" :key="p.id" :class="{ 'is-missing': !p.fourni }">
                        <Icon :name="p.fourni ? 'check-circle' : 'file-dashed'" />
                        <span>
                            {{ p.libelle }}
                            <small>{{ p.fichier?.name ?? p.existant?.nom_fichier ?? (p.reprise ? `${p.reprise.nom_fichier} (reprise du dossier ${p.reprise.reference})` : 'Manquante') }}</small>
                        </span>
                    </li>
                </ul>
            </dd>
        </div>
    </dl>

    <section class="engagement" aria-labelledby="titre-engagement">
        <h3 id="titre-engagement">V. Engagement du demandeur</h3>
        <p>Je soussigné(e) <strong>{{ demandeur.name }}</strong>,</p>
        <div class="engagement__piece">
            <label class="gf-label" for="piece_identite">CIN / Passeport N°</label>
            <input id="piece_identite" v-model="form.piece_identite" type="text" class="gf-input" maxlength="50" autocomplete="off" required />
            <InputError class="gf-error" :message="form.errors.piece_identite" />
        </div>
        <p>m'engage à :</p>
        <ul class="engagement__liste">
            <li v-for="(e, i) in engagements" :key="i">{{ e }}{{ i === engagements.length - 1 ? '.' : ' ;' }}</li>
        </ul>
        <label class="engagement__case">
            <input id="engagement" v-model="form.engagement" type="checkbox" />
            <span>
                J'accepte ces engagements.
                <small>L'acceptation, signée de votre nom, est datée de l'envoi du dossier (aujourd'hui : {{ formatDate(today) }}).</small>
            </span>
        </label>
        <InputError class="gf-error" :message="form.errors.engagement" />
        <div class="engagement__signature">
            <label class="gf-label" for="signature">Signature</label>
            <p class="engagement__aide">Retapez votre nom complet, <strong>{{ demandeur.name }}</strong>, tel qu'il figure sur votre profil.</p>
            <input id="signature" v-model="form.signature" type="text" class="gf-input" autocomplete="off" spellcheck="false" required :placeholder="demandeur.name" />
            <InputError class="gf-error" :message="form.errors.signature" />
        </div>
    </section>

    <div v-if="aCompleter">
        <label class="gf-label" for="message_complement">Message au validateur (facultatif)</label>
        <textarea id="message_complement" v-model="form.message_complement" class="gf-textarea" rows="3" placeholder="Précisez ce que vous avez modifié ou ajouté"></textarea>
        <InputError class="gf-error" :message="form.errors.message_complement" />
    </div>
</template>

<style scoped>
.hint { font-size: 13.5px; color: var(--ink-3); }

.recap { display: grid; gap: 0; margin: 0; }
.recap__bloc { display: grid; gap: 6px; padding: 14px 0; border-top: 1px solid var(--rule-soft); }
.recap__bloc:first-child { border-top: 0; padding-top: 0; }
.recap dt { display: flex; justify-content: space-between; align-items: baseline; gap: 12px; font: 600 10.5px/1.3 var(--f-display); text-transform: uppercase; letter-spacing: 0.04em; color: var(--ink-3); }
.recap dd { margin: 0; font-size: 14px; color: var(--ink); overflow-wrap: anywhere; }
.recap__sub { color: var(--ink-2); font-size: 13.5px; }
.recap__edit { padding: 0; background: none; border: 0; font: 600 12.5px var(--f-body); text-transform: none; letter-spacing: 0; color: var(--water); cursor: pointer; }
.recap__edit:hover { text-decoration: underline; }
.recap__texte { white-space: pre-line; color: var(--ink-2); max-width: 75ch; }
.recap__res { display: flex; align-items: flex-start; gap: 6px; font-size: 13px; }
.recap__res svg { width: 16px; height: 16px; flex-shrink: 0; margin-top: 1px; }
.recap__res--ok svg { color: var(--forest); }
.recap__res--warn svg { color: var(--ochre); }
.recap__res--block { color: var(--signal); font-weight: 600; }
.recap__pieces { list-style: none; margin: 0; padding: 0; display: grid; gap: 6px; }
.recap__pieces li { display: grid; grid-template-columns: 18px minmax(0, 1fr); gap: 8px; align-items: start; }
.recap__pieces svg { width: 18px; height: 18px; color: var(--forest); }
.recap__pieces small { display: block; font-size: 12.5px; color: var(--ink-3); }
.recap__pieces .is-missing svg, .recap__pieces .is-missing small { color: var(--ochre); }

.engagement { display: grid; gap: 10px; padding: 16px 18px; background: var(--sunk); border: 1px solid var(--rule); border-radius: var(--r-sm); font-size: 14px; color: var(--ink-2); }
.engagement h3 { font-size: 15px; font-weight: 700; color: var(--ink); }
.engagement strong { color: var(--ink); }
.engagement__piece { max-width: 320px; }
.engagement__liste { margin: 0; padding-left: 20px; display: grid; gap: 3px; list-style: disc; }
.engagement__case { display: flex; align-items: flex-start; gap: 10px; padding: 10px 12px; background: var(--surface); border: 1px solid var(--rule); border-radius: var(--r-sm); font-weight: 600; color: var(--ink); cursor: pointer; }
.engagement__case:has(input:checked) { border-color: var(--forest); }
.engagement__case:has(input:focus-visible) { outline: 2px solid var(--water); outline-offset: 2px; }
.engagement__case input { margin-top: 3px; accent-color: var(--forest); flex-shrink: 0; }
.engagement__signature { max-width: 420px; }
.engagement__aide { margin: 0 0 6px; font-size: 13px; color: var(--ink-3); }
.engagement__case small { display: block; margin-top: 2px; font-size: 12.5px; font-weight: 400; color: var(--ink-3); }
</style>
