<?php

declare(strict_types=1);

/*
 * French texts of the DirectAdmin plugin's own code (DA-24), on top of the shared core's locales/fr.php: the build
 * merges both into core/locales/fr.php. Key = the English text in the code; {name} placeholders stay as they are.
 * Only texts the core file does not have; tools/i18n.py checks that this file covers exactly those.
 */
return [
    'Back to SSL Certificates' => 'Retour aux certificats SSL',
    'DirectAdmin could not add the DNS record.' => 'DirectAdmin n\'a pas pu ajouter l\'enregistrement DNS.',
    'DirectAdmin could not be reached on this server ({error}).' => 'DirectAdmin est injoignable sur ce serveur ({error}).',
    'DirectAdmin could not be reached on this server.' => 'DirectAdmin est injoignable sur ce serveur.',
    'DirectAdmin did not accept the login (HTTP {status}). Please log in again.' => 'DirectAdmin n\'a pas accepté la connexion (HTTP {status}). Veuillez vous reconnecter.',
    'DirectAdmin gave an answer the plugin cannot read ({command}, HTTP {status}).' => 'DirectAdmin a donné une réponse que le plugin ne peut pas lire ({command}, HTTP {status}).',
    'DirectAdmin refused the request without a reason.' => 'DirectAdmin a refusé la demande sans en donner la raison.',
    'DirectAdmin refused the request: {reason}.' => 'DirectAdmin a refusé la demande : {reason}.',
    'PHP has no curl on this server.' => 'PHP n\'a pas l\'extension curl sur ce serveur.',
    'The ACME settings of the server certificate could not be changed.' => 'Les réglages ACME du certificat du serveur n\'ont pas pu être modifiés.',
    'The ACME settings of the server certificate could not be read.' => 'Les réglages ACME du certificat du serveur n\'ont pas pu être lus.',
    'The ACME settings of {domain} could not be changed.' => 'Les réglages ACME de {domain} n\'ont pas pu être modifiés.',
    'The ACME settings of {domain} could not be read.' => 'Les réglages ACME de {domain} n\'ont pas pu être lus.',
    'The DirectAdmin login key for the background job is missing.' => 'La clé de connexion DirectAdmin de la tâche en arrière-plan est absente.',
    'The DirectAdmin session was not found.' => 'La session DirectAdmin est introuvable.',
    'The folder for private keys could not be created in your home directory.' => 'Le dossier des clés privées n\'a pas pu être créé dans votre répertoire personnel.',
    'The list of your domains could not be read from DirectAdmin.' => 'La liste de vos domaines n\'a pas pu être lue dans DirectAdmin.',
    'The private key could not be created.' => 'La clé privée n\'a pas pu être créée.',
    'The private key could not be saved (is the disk full?).' => 'La clé privée n\'a pas pu être enregistrée (le disque est-il plein ?).',
    'The private key is no longer on this server.' => 'La clé privée n\'est plus sur ce serveur.',
    'The validation file could not be written to {folder}.' => 'Le fichier de validation n\'a pas pu être écrit dans {folder}.',
    'The validation folder of the server host name ({folder}) is not ready. Open SSL Certificates at the administrator level once, or let the next background run (ten minutes) set it up again.' => 'Le dossier de validation du nom d\'hôte du serveur ({folder}) n\'est pas prêt. Ouvrez une fois Certificats SSL au niveau administrateur, ou laissez la prochaine exécution en arrière-plan (dix minutes) le remettre en place.',
    'This domain pointer redirects to its domain, so the certificate authority cannot read a validation file on it. Choose a DNS record as the proof for this name.' => 'Ce pointeur de domaine redirige vers son domaine : l\'autorité de certification ne peut donc pas y lire de fichier de validation. Choisissez un enregistrement DNS comme preuve pour ce nom.',
    'under SSL Certificates, pasted together with its certificate (DirectAdmin takes no key on its own)' => 'dans Certificats SSL, collée avec son certificat (DirectAdmin n\'accepte pas de clé seule)',
];
