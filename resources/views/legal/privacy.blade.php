@extends('layouts.app')

@section('title', 'Politique de confidentialité — Khalil Déco')

@section('content')
    <div class="mx-auto max-w-3xl px-6 py-16 sm:px-10">
        <p class="text-xs font-semibold uppercase tracking-[0.2em] text-grey">Informations légales</p>
        <h1 class="mt-3 font-display text-3xl font-normal italic text-secondary-shade sm:text-4xl">Politique de confidentialité</h1>

        <div class="mt-10 space-y-8 text-sm leading-7 text-grey">
            <section>
                <h2 class="font-semibold text-secondary-shade">Données que nous recueillons</h2>
                <p class="mt-2">Lors d’une commande ou de la création d’un compte, nous recueillons les informations nécessaires au service : nom, adresse e-mail, téléphone, adresse de livraison et détails de commande. Si vous choisissez Google pour vous connecter, Google nous transmet les informations de profil autorisées, notamment votre nom et votre adresse e-mail ; nous ne recevons pas votre mot de passe Google.</p>
                <p class="mt-2">Si vous vous inscrivez à notre newsletter, nous utilisons votre adresse e-mail pour vous envoyer nos actualités et offres.</p>
            </section>
            <section>
                <h2 class="font-semibold text-secondary-shade">Utilisation de vos données</h2>
                <p class="mt-2">Ces données servent à gérer votre compte, traiter et livrer vos commandes, vous contacter au sujet d’une commande, répondre à vos demandes, sécuriser le site et, si vous y avez consenti, vous envoyer la newsletter.</p>
            </section>
            <section>
                <h2 class="font-semibold text-secondary-shade">Partage et conservation</h2>
                <p class="mt-2">Les informations ne sont communiquées qu’aux prestataires nécessaires au fonctionnement du service, comme les prestataires de paiement, de livraison, d’hébergement et d’envoi d’e-mails. Elles sont conservées pendant la durée nécessaire à ces finalités et aux obligations légales applicables.</p>
            </section>
            <section>
                <h2 class="font-semibold text-secondary-shade">Cookies et stockage sur votre appareil</h2>
                <p class="mt-2">Le site utilise des éléments de stockage de session nécessaires à la connexion et au panier. Il peut aussi enregistrer vos favoris dans le stockage local de votre navigateur. Vous pouvez gérer ou effacer ces données depuis les réglages de votre navigateur ; certaines fonctions du site pourraient alors ne plus être disponibles.</p>
            </section>
            <section>
                <h2 class="font-semibold text-secondary-shade">Vos choix et vos droits</h2>
                <p class="mt-2">Vous pouvez vous désinscrire de la newsletter depuis le lien présent dans nos e-mails. Pour demander l’accès à vos données, leur rectification ou leur suppression, ou poser une question sur leur traitement, contactez Khalil Déco à l’aide des coordonnées affichées sur le site.</p>
            </section>
            <p>Pour revenir à la boutique, consultez la <a href="{{ route('home') }}" class="font-semibold text-primary underline">page d’accueil</a>.</p>
        </div>
    </div>
@endsection
