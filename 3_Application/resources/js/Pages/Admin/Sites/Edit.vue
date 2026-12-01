<script setup>
import Icon from '@/Components/Icon.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, Link } from '@inertiajs/vue3';
import InputError from '@/Components/InputError.vue';
import MapComponent from '@/Components/MapComponent.vue';
import PhotosSite from './Partials/PhotosSite.vue';
import ReglesAnalyseSite from './Partials/ReglesAnalyseSite.vue';

const props = defineProps({ site: Object, photosMax: { type: Number, default: 12 } });
const form = useForm({
    nom: props.site.nom,
    description: props.site.description || '',
    capacite_accueil: props.site.capacite_accueil ?? '',
    lien_photos: props.site.lien_photos ?? '',
    // AJOUT RAPIDE : nouveau champ pré-rempli avec la valeur enregistrée
    // superficie_ha: props.site.superficie_ha ?? '',
    conditions: (props.site.conditions ?? []).map(({ id, libelle }) => ({ id, libelle })),
    polygone_coordonnees: props.site.polygone_coordonnees || [],
});
const submit = () => form.put(route('admin.sites.update', props.site.id));

const handleFileUpload = (event) => {
    const file = event.target.files[0];
    if (!file) return;

    const reader = new FileReader();
    reader.onload = (e) => {
        try {
            const data = JSON.parse(e.target.result);
            let ring = null;

            if (data.type === 'FeatureCollection' && data.features && data.features.length > 0) {
                const geom = data.features[0].geometry;
                if (geom.type === 'Polygon') ring = geom.coordinates[0];
                else if (geom.type === 'MultiPolygon') ring = geom.coordinates[0][0];
            } else if (data.type === 'Polygon') {
                ring = data.coordinates[0];
            } else if (data.type === 'MultiPolygon') {
                ring = data.coordinates[0][0];
            }

            if (ring) {
                const isValidLonLat = ring.every(pt => Math.abs(pt[0]) <= 180 && Math.abs(pt[1]) <= 90);
                if (!isValidLonLat) {
                    alert("Attention : Le fichier GeoJSON semble utiliser un système de projection spécifique (ex: Laborde, UTM). Les coordonnées GPS standards (EPSG:4326) sont requises.");
                    return;
                }
                form.polygone_coordonnees = ring.map(pt => ({ lat: pt[1], lng: pt[0] }));
            } else {
                alert("Impossible de trouver un polygone valide dans ce fichier GeoJSON.");
            }
        } catch (error) {
            alert("Erreur lors de la lecture du fichier GeoJSON.");
        }
        event.target.value = ''; // Reset input
    };
    reader.readAsText(file);
};
</script>

<template>
    <Head title="Modifier l'aire protégée" />
    <AuthenticatedLayout>
        <template #header>
            <div style="display:flex;align-items:center;gap:12px">
                <Link :href="route('admin.sites.index')" class="back-link">
                    <Icon name="arrow-left" />
                    Retour
                </Link>
                <span class="ph-title">Modifier : {{ site.nom }}</span>
            </div>
        </template>
        <div style="max-width:720px">
            <div class="glass-form-wrap">
                <form @submit.prevent="submit" class="gf-body">
                    <div>
                        <label class="gf-label">Nom de l'aire protégée *</label>
                        <input type="text" class="gf-input" v-model="form.nom" required />
                        <InputError class="gf-error" :message="form.errors.nom" />
                    </div>
                    <div>
                        <label class="gf-label">Description</label>
                        <textarea class="gf-textarea" v-model="form.description" rows="3"></textarea>
                        <InputError class="gf-error" :message="form.errors.description" />
                    </div>
                    <div>
                        <label class="gf-label" for="lien_photos">Banque d'images complète (lien)</label>
                        <input id="lien_photos" type="url" class="gf-input" v-model="form.lien_photos" placeholder="https://… (album Google Photos, Drive, Flickr, site de Fanamby)" />
                        <p class="gf-hint">Facultatif. Proposé dans la galerie « Voir les photos » pour voir toutes les photos en pleine qualité.</p>
                        <InputError class="gf-error" :message="form.errors.lien_photos" />
                    </div>
                    <!-- AJOUT RAPIDE : même champ que dans Sites/Create.vue
                    <div>
                        <label class="gf-label" for="superficie_ha">Superficie (ha)</label>
                        <input id="superficie_ha" type="number" min="1" class="gf-input" v-model="form.superficie_ha" />
                        <InputError class="gf-error" :message="form.errors.superficie_ha" />
                    </div>
                    -->
                    <ReglesAnalyseSite :form="form" />
                    <div>
                        <div style="display:flex; justify-content: space-between; align-items:flex-end; margin-bottom: 8px;">
                            <label class="gf-label" style="margin-bottom:0;">Délimitation géographique</label>
                            <label class="btn-ghost" style="cursor:pointer; padding: 4px 12px; font-size:12px; display:inline-flex; align-items:center; gap:6px;">
                                <Icon name="upload-simple" style="width:16px;height:16px;" />
                                Importer GeoJSON
                                <input type="file" accept=".geojson,.json" @change="handleFileUpload" style="display:none;" />
                            </label>
                        </div>
                        <div class="map-box">
                            <MapComponent v-model="form.polygone_coordonnees" :editable="true" />
                        </div>
                        <InputError class="gf-error" :message="form.errors.polygone_coordonnees" />
                    </div>
                    <div class="gf-footer">
                        <Link :href="route('admin.sites.index')" class="btn-ghost">Annuler</Link>
                        <button type="submit" :disabled="form.processing" class="btn-accent">
                            Mettre à jour
                        </button>
                    </div>
                </form>
            </div>
            <PhotosSite :site="site" :max="photosMax" />
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
.map-box { border: 1px solid var(--c-line); border-radius: var(--radius-md); overflow: hidden; min-height: 280px; box-shadow: none; }
.gf-footer { display: flex; justify-content: flex-end; gap: 10px; padding-top: 4px; }
</style>
