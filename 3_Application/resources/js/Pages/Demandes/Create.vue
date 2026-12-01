<script setup>
import Icon from '@/Components/Icon.vue';
import ApercuFormulaireDemande from '@/Components/Apercu/ApercuFormulaireDemande.vue';
import CadreApercu from '@/Components/Apercu/CadreApercu.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import EtapeAirePeriode from '@/Pages/Demandes/Partials/EtapeAirePeriode.vue';
import EtapeDemandeur from '@/Pages/Demandes/Partials/EtapeDemandeur.vue';
import EtapePieces from '@/Pages/Demandes/Partials/EtapePieces.vue';
import EtapeProjet from '@/Pages/Demandes/Partials/EtapeProjet.vue';
import EtapeRecap from '@/Pages/Demandes/Partials/EtapeRecap.vue';
import VerificationCalendrier from '@/Pages/Demandes/Partials/VerificationCalendrier.vue';
import { Head, useForm, Link } from '@inertiajs/vue3';
import { computed, nextTick, ref, watch } from 'vue';

// Formulaire en étapes, dans l'ordre du formulaire papier de Fanamby (I. demandeur, II. projet,
// V. engagement) : la page garde les données, la vérification et l'envoi ;
// chaque étape et la colonne du calendrier sont des composants de Partials/.
const props = defineProps({
    sites: Array,
    types: Array,
    // Compte connecté et ses coordonnées (sections I et V) : name, email, organisation, fonction, adresse, telephone, piece_identite
    demandeur: { type: Object, required: true },
    // Engagements du demandeur (section V), à accepter à chaque envoi
    engagements: { type: Array, default: () => [] },
    periodes: { type: Array, default: () => [] },
    // Pièces réutilisables déjà déposées dans un autre dossier, par id de pièce requise ({ id, nom_fichier, depose_le, reference })
    reutilisables: { type: [Object, Array], default: () => ({}) },
    // Présent en modification (brouillon ou dossier à compléter)
    demande: { type: Object, default: null },
    complement: { type: String, default: null },
    // Partie à compléter choisie par le validateur (libellé)
    complementPartie: { type: String, default: null },
    // Point à clarifier : un champ de réponse apparaît dans « Informations sur la demande »
    clarificationDemandee: { type: Boolean, default: false },
    // Étape ouverte d'emblée (lien d'une notification de complément ou de signalement)
    etapeInitiale: { type: String, default: null },
});

const enEdition = computed(() => props.demande !== null);
const aCompleter = computed(() => props.demande?.statut?.code === 'a_completer');

// Stockage des fichiers uploades separement (avant transfert dans le form)
const uploadedFiles = ref({});
// Pièces réutilisables que le demandeur a choisi de ne pas reprendre, par id de pièce requise
const ecartees = ref({});

const form = useForm({
    // I. Informations sur le demandeur (enregistrées sur le compte)
    organisation: props.demandeur.organisation ?? '',
    fonction: props.demandeur.fonction ?? '',
    adresse: props.demandeur.adresse ?? '',
    telephone: props.demandeur.telephone ?? '',
    // II. Informations sur la demande
    titre: props.demande?.titre ?? '',
    type_demande_id: props.demande?.type_demande_id ?? '',
    type_precision: props.demande?.type_precision ?? '',
    description: props.demande?.description ?? '',
    objectifs: props.demande?.objectifs ?? '',
    // Réponse à un point à clarifier demandé par le validateur (complément « clarification »)
    clarification: props.demande?.clarification ?? '',
    // Demande de dérogation (dates sur une période bloquante) : pourquoi ces dates sont indispensables
    derogation_motif: props.demande?.derogation_motif ?? '',
    site_id: props.demande?.site_id ?? '',
    date_arrivee: props.demande?.date_arrivee?.slice(0, 10) ?? '',
    date_debut: props.demande?.date_debut?.slice(0, 10) ?? '',
    date_fin: props.demande?.date_fin?.slice(0, 10) ?? '',
    equipe_nombre: String(props.demande?.equipe_nombre ?? '1'),
    // V. Engagement du demandeur : l'acceptation est renouvelée à chaque envoi
    piece_identite: props.demandeur.piece_identite ?? '',
    engagement: false,
    // Signature : le nom complet du profil, retapé à chaque envoi
    signature: '',
    message_complement: '',
    // AJOUT RAPIDE : nouveau champ envoyé au serveur (même nom que dans DemandeRequest::rules()).
    // L'ajouter aussi dans les champs de son étape (ETAPES) et, s'il est obligatoire, dans erreursEtape().
    // materiel: props.demande?.materiel ?? '',
});

const typeSelectionne = computed(() => props.types.find(t => t.id === form.type_demande_id));
const siteSelectionne = computed(() => props.sites.find(s => s.id === form.site_id));

// Pièces déjà envoyées (modification), indexées par id de la pièce requise
const docsExistants = computed(() => Object.fromEntries((props.demande?.documents ?? []).map(d => [d.document_requis_id, d])));

// Date du jour au format AAAA-MM-JJ (heure locale) pour bloquer les dates passées
const today = (() => {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
})();

// Une demande ne dépasse pas 6 mois : fin des activités au plus tard 6 mois après l'arrivée sur le terrain
// (à défaut le début), sans déborder sur le mois suivant (31 août → 28 février), comme DemandeRequest
const DUREE_MAX_MOIS = 6;
const finMax = computed(() => {
    const depart = form.date_arrivee || form.date_debut;
    if (!depart) return '';
    const [annee, mois, jour] = depart.split('-').map(Number);
    const total = mois - 1 + DUREE_MAX_MOIS;
    const a = annee + Math.floor(total / 12);
    const m = total % 12;
    const j = Math.min(jour, new Date(a, m + 1, 0).getDate());
    return `${a}-${String(m + 1).padStart(2, '0')}-${String(j).padStart(2, '0')}`;
});

// ── Périodes sensibles : alerte en direct avant l'envoi ──
const periodesSite = computed(() => props.periodes.filter(p => p.site_id === form.site_id));
// Comparaison de chaînes AAAA-MM-JJ : deux intervalles se chevauchent si chacun commence avant la fin de l'autre
const surLesDates = (p) => p.date_debut <= (form.date_fin || form.date_debut) && p.date_fin >= form.date_debut;
const chevauchements = computed(() => (form.date_debut ? periodesSite.value.filter(surLesDates) : []));
// État de chaque site sur les dates choisies, pour colorer la carte (null tant qu'il n'y a pas de dates)
const etatsSites = computed(() => {
    if (!form.date_debut) return null;
    const etats = {};
    props.periodes.filter(surLesDates).forEach((p) => {
        etats[p.site_id] = p.niveau_restriction === 'bloquant' ? 'bloquant' : (etats[p.site_id] ?? 'avertissement');
    });
    return etats;
});
// Période bloquante sur les dates : la demande n'est pas refusée, elle devient une demande de dérogation
// (justification obligatoire, bouton « Contacter Fanamby : demander une dérogation »)
const periodesBloquantes = computed(() => chevauchements.value.filter(p => p.niveau_restriction === 'bloquant'));
const bloquant = computed(() => periodesBloquantes.value.length > 0);
// État du calendrier du site choisi, affiché dans le récapitulatif et dans la colonne de vérification
const calendrier = computed(() => {
    if (!form.date_debut) return 'aucun';
    if (bloquant.value) return 'bloquant';
    return chevauchements.value.length ? 'sensible' : 'ouvert';
});

// ── Analyse automatique du séjour par le serveur (AnalyseDemande, le moteur qui analysera l'envoi),
// relancée 300 ms après le dernier changement de l'aire protégée, des dates ou de l'équipe ──
const analyse = ref(null);
const analyseEnCours = ref(false);
let minuteurAnalyse = null;
let derniereAnalyse = 0;
const analyser = async () => {
    const numero = ++derniereAnalyse;
    analyseEnCours.value = true;
    try {
        const { data } = await window.axios.post(route('demandes.analyse'), {
            site_id: form.site_id,
            date_debut: form.date_debut,
            date_fin: form.date_fin,
            equipe_nombre: form.equipe_nombre || null,
            demande_id: props.demande?.id ?? null,
        });
        if (numero === derniereAnalyse) analyse.value = data;
    } catch {
        // Saisie encore invalide (équipe à 0…) : la colonne revient à la vérification du calendrier.
        if (numero === derniereAnalyse) analyse.value = null;
    } finally {
        if (numero === derniereAnalyse) analyseEnCours.value = false;
    }
};
watch(() => [form.site_id, form.date_debut, form.date_fin, form.equipe_nombre], () => {
    clearTimeout(minuteurAnalyse);
    if (!form.site_id || !form.date_debut || !form.date_fin || form.date_fin < form.date_debut) {
        derniereAnalyse++; // une réponse encore attendue sera ignorée
        analyse.value = null;
        analyseEnCours.value = false;
        return;
    }
    analyseEnCours.value = true;
    minuteurAnalyse = setTimeout(analyser, 300);
}, { immediate: true });

// ── Colonne de droite : carte et calendrier, ou aperçu du formulaire de demande ──
const volet = ref('carte');
// Le formulaire tel qu'il sera généré à l'envoi : la précision n'est gardée que pour un type qui la demande
// (comme DemandeController), et l'engagement accepté puis signé est daté de l'envoi.
const apercuFormulaire = computed(() => ({
    ...form.data(),
    user: {
        ...props.demandeur,
        organisation: form.organisation,
        fonction: form.fonction,
        adresse: form.adresse,
        telephone: form.telephone,
        piece_identite: form.piece_identite,
    },
    type_precision: typeSelectionne.value?.precision_requise ? form.type_precision : '',
    date_soumission: form.engagement ? new Date() : null,
    reference: props.demande?.reference ?? null,
}));

// Quand le type change, on vide les fichiers precedemment choisis
function onTypeChange() {
    uploadedFiles.value = {};
    ecartees.value = {};
}

// Reprendre ou non une pièce déjà déposée dans un autre dossier
function ecarterReprise(docId, ecarter) {
    ecartees.value[docId] = ecarter;
    if (!ecarter) form.clearErrors('doc_' + docId);
}

// Un fichier choisi efface le message « pièce obligatoire » de cette pièce
function choisirFichier(docId, file) {
    if (file) {
        uploadedFiles.value['doc_' + docId] = file;
        form.clearErrors('doc_' + docId);
    } else {
        delete uploadedFiles.value['doc_' + docId];
    }
}

// action : 'soumettre' (dossier complet) ou 'brouillon' (enregistrement partiel)
function envoyer(action) {
    const docsRequis = typeSelectionne.value?.documents_requis ?? [];
    const docs = {};
    docsRequis.forEach((doc) => {
        const key = 'doc_' + doc.id;
        if (uploadedFiles.value[key]) {
            docs[key] = uploadedFiles.value[key];
        }
    });

    // Laravel attend doc_{id de la pièce requise} à la racine du multipart, pas sous documents[].
    // En modification : POST + _method=PUT, car PHP ne lit pas les fichiers d'un vrai PUT multipart.
    const extra = enEdition.value ? { _method: 'put' } : {};
    const url = enEdition.value ? route('demandes.update', props.demande.id) : route('demandes.store');

    // Pièces reprises d'un autre dossier : le serveur copie lui-même le fichier
    const reprendre = pieces.value.filter(p => p.reprise).map(p => p.id);

    form.transform((data) => ({ ...data, ...docs, ...extra, reprendre, action }))
        .post(url, {
            forceFormData: true,
            preserveScroll: true,
            onError: allerAuxErreurs,
            onFinish: () => form.transform((data) => data),
        });
}

const titre = computed(() => {
    if (aCompleter.value) return `Compléter la demande ${props.demande.reference}`;
    if (enEdition.value) return `Brouillon ${props.demande.reference}`;
    return 'Nouvelle demande d\'accès';
});

// Pièces exigées par le type choisi, avec le fichier choisi pendant la saisie, celui déjà envoyé,
// ou à défaut celui d'un autre dossier pour une pièce réutilisable (reprise d'office, sauf si écartée)
const piecesRequises = computed(() => typeSelectionne.value?.documents_requis ?? []);
const pieces = computed(() => piecesRequises.value.map((doc) => {
    const fichier = uploadedFiles.value['doc_' + doc.id] ?? null;
    const existant = docsExistants.value[doc.id] ?? null;
    const reutilisable = props.reutilisables[doc.id] ?? null;
    const reprise = !fichier && !existant && !ecartees.value[doc.id] ? reutilisable : null;
    return { ...doc, fichier, existant, reutilisable, reprise, fourni: Boolean(fichier || existant || reprise) };
}));

// ── Parcours en étapes : chaque étape est vérifiée avant de passer à la suivante ──
// titre : libellé court de la barre d'étapes ; entete : titre affiché au-dessus de l'étape
// AJOUT RAPIDE : un nouveau champ va dans « champs » de son étape (ex. 'materiel' dans l'étape 'projet'),
// pour que ses erreurs ramènent à la bonne étape.
const ETAPES = [
    { id: 'demandeur', titre: 'Demandeur', entete: 'I. Informations sur le demandeur', champs: ['organisation', 'fonction', 'adresse', 'telephone'] },
    { id: 'projet', titre: 'Projet', entete: 'II. Informations sur la demande', champs: ['titre', 'type_demande_id', 'type_precision', 'description', 'objectifs', 'clarification'] },
    { id: 'aire', titre: 'Aire et période', entete: 'Aire protégée et période prévue', champs: ['site_id', 'date_arrivee', 'date_debut', 'date_fin', 'equipe_nombre', 'derogation_motif'] },
    { id: 'pieces', titre: 'Pièces', entete: 'Pièces à joindre', champs: [] },
    { id: 'engagement', titre: 'Engagement', entete: 'Récapitulatif et engagement', champs: ['piece_identite', 'engagement', 'signature', 'message_complement'] },
];
// L'étape des pièces n'apparaît que si le type de projet en exige (ou n'est pas encore choisi)
const etapes = computed(() => ETAPES.filter(e => e.id !== 'pieces' || !typeSelectionne.value || typeSelectionne.value.documents_requis?.length));
const champsEtape = (id) => (id === 'pieces' ? piecesRequises.value.map(d => 'doc_' + d.id) : ETAPES.find(e => e.id === id).champs);
const etapeDuChamp = (champ) => (champ.startsWith('doc_') ? 'pieces' : ETAPES.find(e => e.champs.includes(champ))?.id ?? 'demandeur');
const vide = (valeur) => !String(valeur ?? '').trim();
// Comme DocumentsOfficiels::signatureValide : casse, accents et espaces ne comptent pas
const normaliserNom = (nom) => String(nom ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/\s+/g, ' ').trim().toLowerCase();

// Mêmes exigences que le serveur pour une soumission (App\Http\Requests\DemandeRequest)
function erreursEtape(id) {
    const err = {};
    if (id === 'demandeur') {
        if (vide(form.organisation)) err.organisation = 'Indiquez votre institution, société de production ou organisation.';
        if (vide(form.fonction)) err.fonction = 'Indiquez votre fonction.';
        if (vide(form.adresse)) err.adresse = 'Indiquez votre adresse.';
        if (vide(form.telephone)) err.telephone = 'Indiquez votre numéro de téléphone.';
        else if (!/^[0-9 +().-]+$/.test(form.telephone.trim())) err.telephone = 'Le numéro de téléphone ne peut contenir que des chiffres, des espaces et les signes + ( ) - .';
    } else if (id === 'projet') {
        if (vide(form.titre)) err.titre = 'Donnez un titre au projet.';
        if (!form.type_demande_id) err.type_demande_id = 'Choisissez un type de projet.';
        else if (typeSelectionne.value?.precision_requise && vide(form.type_precision)) err.type_precision = 'Précisez le type de projet.';
        if (vide(form.description)) err.description = 'Résumez le projet.';
        if (vide(form.objectifs)) err.objectifs = 'Indiquez le ou les objectifs principaux du projet.';
        if (props.clarificationDemandee && vide(form.clarification)) err.clarification = 'Répondez au point à clarifier demandé par le validateur.';
        // AJOUT RAPIDE : contrôle d'un nouveau champ obligatoire (même message que dans DemandeRequest::messages())
        // if (vide(form.materiel)) err.materiel = 'Indiquez le matériel de prise de vue (drone, trépied…).';
    } else if (id === 'aire') {
        if (!form.site_id) err.site_id = 'Choisissez une aire protégée.';
        if (!form.date_arrivee) err.date_arrivee = 'Indiquez la date d\'arrivée sur le terrain.';
        else if (form.date_arrivee < today) err.date_arrivee = 'La date d\'arrivée ne peut pas être antérieure à aujourd\'hui.';
        else if (form.date_debut && form.date_arrivee > form.date_debut) err.date_arrivee = 'L\'arrivée sur le terrain doit avoir lieu au plus tard le jour du début des activités.';
        if (!form.date_debut) err.date_debut = 'Indiquez la date de début des activités.';
        else if (form.date_debut < today) err.date_debut = 'La date de début ne peut pas être antérieure à aujourd\'hui.';
        if (bloquant.value && vide(form.derogation_motif)) {
            err.derogation_motif = 'Vos dates tombent pendant une période d\'interdiction : expliquez pourquoi elles sont indispensables pour demander une dérogation à Fanamby.';
        }
        if (!form.date_fin) err.date_fin = 'Indiquez la date de fin.';
        else if (form.date_debut && form.date_fin < form.date_debut) err.date_fin = 'La date de fin doit être postérieure ou égale à la date de début.';
        else if (finMax.value && form.date_fin > finMax.value) {
            err.date_fin = `Une demande ne peut pas dépasser ${DUREE_MAX_MOIS} mois, de l'arrivée sur le terrain à la fin des activités : fin au plus tard le ${finMax.value.split('-').reverse().join('/')}.`;
        }
        const equipe = Number(form.equipe_nombre);
        if (!Number.isInteger(equipe) || equipe < 1) err.equipe_nombre = 'L\'équipe compte au moins une personne.';
    } else if (id === 'pieces') {
        pieces.value.filter(p => !p.fourni).forEach((p) => { err['doc_' + p.id] = `Le document '${p.libelle}' est obligatoire.`; });
    } else if (id === 'engagement') {
        if (vide(form.piece_identite)) err.piece_identite = 'Indiquez le numéro de votre CIN ou de votre passeport.';
        if (!form.engagement) err.engagement = 'Acceptez les engagements du demandeur pour envoyer la demande.';
        if (vide(form.signature) || normaliserNom(form.signature) !== normaliserNom(props.demandeur.name)) {
            err.signature = `Pour signer, retapez exactement votre nom complet : ${props.demandeur.name}.`;
        }
    }
    return err;
}
const etapeComplete = (id) => Object.keys(erreursEtape(id)).length === 0;
// Une étape est accessible quand toutes les précédentes sont complètes
const accessible = (i) => etapes.value.slice(0, i).every(e => etapeComplete(e.id));
const etapeEnErreur = (id) => Object.keys(form.errors).some(k => etapeDuChamp(k) === id);

// Création : première étape. Arrivée depuis une notification (complément, signalement) : l'étape
// visée, si les précédentes sont complètes. Reprise d'un dossier : première étape incomplète
// (au plus tard l'engagement, qui n'est jamais pré-coché).
const indexDemande = etapes.value.findIndex(e => e.id === props.etapeInitiale);
const etape = ref(indexDemande >= 0 && accessible(indexDemande)
    ? props.etapeInitiale
    : (enEdition.value ? (etapes.value.find(e => !etapeComplete(e.id))?.id ?? 'engagement') : 'demandeur'));
const indexEtape = computed(() => Math.max(0, etapes.value.findIndex(e => e.id === etape.value)));
const titreEtape = computed(() => ETAPES.find(e => e.id === etape.value).entete);
const derniere = computed(() => indexEtape.value === etapes.value.length - 1);
const formEl = ref(null);

function allerA(id) {
    etape.value = id;
    nextTick(() => {
        formEl.value?.querySelector('.fs__head h2')?.focus({ preventScroll: true });
        const haut = formEl.value?.getBoundingClientRect().top ?? 0;
        if (haut < 0) window.scrollBy({ top: haut - 96 });
    });
}

// Affiche les erreurs de l'étape ; renvoie false si elle est incomplète
function verifierEtape(id) {
    const err = erreursEtape(id);
    const champs = champsEtape(id);
    if (champs.length) form.clearErrors(...champs);
    if (Object.keys(err).length) {
        form.setError(err);
        return false;
    }
    return true;
}

function focusPremiereErreur() {
    nextTick(() => {
        const champ = champsEtape(etape.value).find(c => form.errors[c]);
        if (champ) document.getElementById(champ)?.focus();
    });
}

function suivant() {
    if (!verifierEtape(etape.value)) return focusPremiereErreur();
    allerA(etapes.value[indexEtape.value + 1].id);
}

const precedent = () => allerA(etapes.value[indexEtape.value - 1].id);

// Entrée dans un champ ou bouton principal : étape suivante, ou envoi depuis le récapitulatif
function valider() {
    if (!derniere.value) return suivant();
    const incomplete = etapes.value.find(e => !verifierEtape(e.id));
    if (incomplete) {
        allerA(incomplete.id);
        return focusPremiereErreur();
    }
    envoyer('soumettre');
}

// Erreurs renvoyées par le serveur : retour à la première étape concernée
function allerAuxErreurs(errors) {
    const ids = etapes.value.map(e => e.id);
    const premiere = Object.keys(errors).map(k => ids.indexOf(etapeDuChamp(k))).filter(i => i >= 0).sort((a, b) => a - b)[0];
    if (premiere !== undefined) {
        allerA(ids[premiere]);
        focusPremiereErreur();
    }
}
</script>

<template>
    <Head :title="titre" />
    <AuthenticatedLayout>
        <template #header>
            <div class="head">
                <Link :href="enEdition ? route('demandes.show', demande.id) : route('demandes.index')" class="back-link">
                    <Icon name="arrow-left" />
                    {{ enEdition ? 'Retour au dossier' : 'Mes demandes' }}
                </Link>
                <div class="page-title">{{ titre }}</div>
            </div>
        </template>

        <section v-if="aCompleter" class="complement-box">
            <Icon name="pencil-simple-line" class="complement-box__icon" />
            <div>
                <p class="complement-box__tag">Complément demandé par le validateur</p>
                <p v-if="complementPartie" class="complement-box__partie">À compléter : <strong>{{ complementPartie }}</strong></p>
                <q v-if="complement" class="complement-box__quote">{{ complement }}</q>
                <p class="complement-box__text">Corrigez les informations ou remplacez les pièces concernées, puis renvoyez le dossier.</p>
            </div>
        </section>
        <!-- Nouvelle demande : inviter à remplir le formulaire avec soin, sans se presser -->
        <p v-else-if="!enEdition" class="conseil">
            <Icon name="hourglass-medium" />
            <span>Prenez le temps de remplir chaque partie avec soin : c'est sur ces informations que Fanamby examine votre demande. Vous pouvez enregistrer un brouillon et y revenir plus tard.</span>
        </p>

        <form ref="formEl" class="create-layout" novalidate @submit.prevent="valider">
            <div class="create-main">
                <nav class="stepper" aria-label="Étapes de la demande">
                    <ol>
                        <li v-for="(e, i) in etapes" :key="e.id">
                            <button
                                type="button"
                                class="stepper__btn"
                                :class="{
                                    'is-current': e.id === etape,
                                    'is-done': e.id !== etape && etapeComplete(e.id) && accessible(i),
                                    'is-error': e.id !== etape && etapeEnErreur(e.id),
                                }"
                                :aria-current="e.id === etape ? 'step' : undefined"
                                :disabled="e.id !== etape && !accessible(i)"
                                @click="allerA(e.id)"
                            >
                                <span class="stepper__n">
                                    <Icon v-if="e.id !== etape && etapeComplete(e.id) && accessible(i)" name="check-fat" />
                                    <template v-else>{{ i + 1 }}</template>
                                </span>
                                <span class="stepper__label">{{ e.titre }}</span>
                            </button>
                        </li>
                    </ol>
                </nav>

                <section class="fs">
                    <header class="fs__head"><span class="fs__n">{{ indexEtape + 1 }}</span><h2 tabindex="-1">{{ titreEtape }}</h2></header>
                    <EtapeDemandeur v-if="etape === 'demandeur'" :form="form" :demandeur="demandeur" />
                    <EtapeProjet v-else-if="etape === 'projet'" :form="form" :types="types" :type-projet="typeSelectionne" :clarification-demandee="clarificationDemandee" :question="complement" @type-change="onTypeChange" />
                    <EtapeAirePeriode v-else-if="etape === 'aire'" :form="form" :sites="sites" :today="today" :fin-max="finMax" :duree-max-mois="DUREE_MAX_MOIS" :periodes-bloquantes="periodesBloquantes" />
                    <EtapePieces v-else-if="etape === 'pieces'" :form="form" :type-projet="typeSelectionne" :pieces="pieces" @fichier="choisirFichier" @ecarter="ecarterReprise" />
                    <EtapeRecap
                        v-else
                        :form="form"
                        :demandeur="demandeur"
                        :engagements="engagements"
                        :type-projet="typeSelectionne"
                        :site="siteSelectionne"
                        :calendrier="calendrier"
                        :analyse="analyse"
                        :pieces="pieces"
                        :a-completer="aCompleter"
                        :today="today"
                        @modifier="allerA"
                    />
                </section>
            </div>

            <aside class="create-side">
                <div v-glisse class="tabs side-tabs" role="tablist" aria-label="Colonne de droite">
                    <button type="button" role="tab" class="tab" :class="{ 'tab--active': volet === 'carte' }" :aria-selected="volet === 'carte'" @click="volet = 'carte'">
                        Carte et analyse
                    </button>
                    <button type="button" role="tab" class="tab" :class="{ 'tab--active': volet === 'apercu' }" :aria-selected="volet === 'apercu'" @click="volet = 'apercu'">
                        Aperçu du formulaire
                    </button>
                </div>

                <!-- v-show : la carte n'est pas recréée à chaque changement d'onglet -->
                <VerificationCalendrier
                    v-show="volet === 'carte'"
                    :sites="sites"
                    :etats="etatsSites"
                    :site="siteSelectionne"
                    :calendrier="calendrier"
                    :periodes="periodesSite"
                    :chevauchements="chevauchements"
                    :analyse="analyse"
                    :analyse-en-cours="analyseEnCours"
                    @select="(id) => (form.site_id = id)"
                />
                <CadreApercu v-if="volet === 'apercu'" titre="Formulaire de demande" sous-titre="Tel qu'il sera généré à l'envoi">
                    <ApercuFormulaireDemande :demande="apercuFormulaire" :types="types" :sites="sites" :engagements="engagements" />
                </CadreApercu>
            </aside>

            <div class="create-actions">
                <span class="create-actions__info">
                    <span class="create-actions__step">Étape {{ indexEtape + 1 }} sur {{ etapes.length }}</span>
                    <span v-if="bloquant" class="create-actions__msg">Dates sur une période d'interdiction : demande de dérogation à Fanamby.</span>
                </span>
                <button v-if="indexEtape > 0" type="button" class="btn-ghost" @click="precedent"><Icon name="arrow-left" />Précédent</button>
                <button v-if="!aCompleter" type="button" class="btn-ghost" :disabled="form.processing" @click="envoyer('brouillon')">Enregistrer le brouillon</button>
                <button v-if="!derniere" type="submit" class="btn-accent">
                    Suivant
                    <Icon name="arrow-right" />
                </button>
                <!-- Sur une période bloquante, l'envoi devient « Contacter Fanamby » : une demande de dérogation -->
                <button v-else type="submit" :disabled="form.processing" class="btn-accent">
                    <Icon v-if="form.processing" name="circle-notch" class="spin" />
                    <Icon v-else :name="bloquant && !aCompleter ? 'envelope-simple' : 'arrow-right'" />
                    {{ aCompleter ? 'Renvoyer le dossier complété' : bloquant ? 'Contacter Fanamby : demander une dérogation' : 'Envoyer la demande' }}
                </button>
            </div>
        </form>
    </AuthenticatedLayout>
</template>

<style scoped>
.head { display: grid; gap: 6px; }
.create-layout { display: grid; grid-template-columns: minmax(0, 1fr) 360px; gap: 20px; align-items: start; }
@media (max-width: 960px) { .create-layout { grid-template-columns: minmax(0, 1fr); } }
.create-main { display: grid; gap: 16px; min-width: 0; }

.fs { display: grid; gap: 16px; padding: 24px; background: var(--surface); border: 1px solid var(--rule); border-radius: var(--r); }
.fs__head { display: flex; align-items: center; gap: 12px; }
.fs__head h2 { font-size: 17px; font-weight: 700; }
.fs__n { display: grid; place-items: center; width: 26px; height: 26px; border: 1.5px solid var(--forest); border-radius: 50%; color: var(--forest); font: 600 12.5px var(--f-mono); }

.fs__head h2:focus { outline: none; }

.stepper ol { list-style: none; margin: 0; padding: 0; display: grid; grid-auto-flow: column; grid-auto-columns: minmax(0, 1fr); gap: 6px; }
.stepper__btn { display: flex; align-items: center; gap: 8px; width: 100%; min-width: 0; padding: 8px 10px; background: var(--surface); border: 1px solid var(--rule); border-radius: var(--r-sm); font-size: 13px; color: var(--ink-3); text-align: left; cursor: pointer; }
.stepper__btn:hover:not(:disabled) { border-color: var(--ink-3); }
.stepper__btn:focus-visible { outline: 2px solid var(--water); outline-offset: 2px; }
.stepper__btn:disabled { opacity: 0.55; cursor: not-allowed; }
.stepper__n { flex-shrink: 0; display: grid; place-items: center; width: 22px; height: 22px; border: 1.5px solid currentColor; border-radius: 50%; font: 600 11.5px var(--f-mono); }
.stepper__n svg { width: 12px; height: 12px; }
.stepper__label { overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
.stepper__btn.is-done { color: var(--forest); }
.stepper__btn.is-done .stepper__n { background: var(--forest-soft); }
.stepper__btn.is-current { border-color: var(--forest); color: var(--ink); box-shadow: inset 0 -2px 0 var(--forest); }
.stepper__btn.is-current .stepper__n { background: var(--forest); border-color: var(--forest); color: #fff; }
.stepper__btn.is-error { border-color: var(--signal-line); color: var(--signal); }
/* Sur petit écran, seul le libellé de l'étape en cours reste affiché */
@media (max-width: 720px) {
    .stepper ol { display: flex; }
    .stepper li { flex: 0 0 auto; }
    .stepper li:has(.is-current) { flex: 1 1 auto; min-width: 0; }
    .stepper__btn { padding: 8px; }
    .stepper__label { display: none; }
    .stepper__btn.is-current .stepper__label { display: inline; }
}

.create-side { display: grid; gap: 12px; align-content: start; min-width: 0; }
.side-tabs { display: grid; grid-template-columns: 1fr 1fr; margin-bottom: 0; }
.side-tabs .tab { justify-content: center; padding-inline: 8px; }

.create-actions {
    grid-column: 1 / -1;
    position: sticky;
    bottom: 0;
    z-index: 5;
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    align-items: center;
    gap: 10px;
    padding: 12px 0;
    background: var(--paper);
    border-top: 1px solid var(--rule);
}
.create-actions__info { display: grid; gap: 2px; margin-right: auto; }
.create-actions__step { font-size: 12.5px; color: var(--ink-3); }
.create-actions__msg { font-size: 13px; font-weight: 600; color: var(--signal); }

.conseil { display: flex; align-items: flex-start; gap: 10px; margin-bottom: 20px; padding: 12px 16px; background: var(--forest-soft); border: 1px solid var(--rule); border-radius: var(--r-sm); font-size: 14px; line-height: 1.5; color: var(--ink-2); }
.conseil svg { flex: 0 0 18px; width: 18px; height: 18px; margin-top: 2px; color: var(--forest); }
.complement-box { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 14px; margin-bottom: 24px; padding: 16px 24px; background: var(--ochre-soft); border: 1px solid var(--ochre-line); border-radius: var(--r); }
.complement-box__icon { width: 24px; height: 24px; color: var(--ochre); }
.complement-box__tag { font: 700 11px/1.3 var(--f-display); text-transform: uppercase; letter-spacing: 0.04em; color: var(--ochre); }
.complement-box__partie { margin-top: 6px; font-size: 14px; color: var(--ink); }
.complement-box__partie strong { font-weight: 700; }
.complement-box__quote { display: block; margin-top: 6px; font-style: italic; quotes: "« " " »"; }
.complement-box__text { margin-top: 4px; font-size: 13.5px; color: var(--ink-2); }
</style>
