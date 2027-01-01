<?php

declare(strict_types=1);

/*
 * French texts of the DirectAdmin plugin's own code (DA-24), on top of the shared core's locales/fr.php: the build
 * merges both into core/locales/fr.php. Key = the English text in the code; {name} placeholders stay as they are.
 * Only texts the core file does not have; tools/i18n.py checks that this file covers exactly those.
 */
return [
    'Back to {product}' => 'Retour à {product}',
    'DirectAdmin could not add the DNS record.' => 'DirectAdmin n\'a pas pu ajouter l\'enregistrement DNS.',
    'DirectAdmin could not be reached on this server ({error}).' => 'DirectAdmin est injoignable sur ce serveur ({error}).',
    'DirectAdmin could not be reached on this server.' => 'DirectAdmin est injoignable sur ce serveur.',
    'DirectAdmin sends its own calls to another address ({address}) and the plugin cannot follow it there.' => 'DirectAdmin renvoie ses propres appels vers une autre adresse ({address}) et le plugin ne peut pas l\'y suivre.',
    'DirectAdmin did not accept the login (HTTP {status}). Please log in again.' => 'DirectAdmin n\'a pas accepté la connexion (HTTP {status}). Veuillez vous reconnecter.',
    'DirectAdmin gave an answer the plugin cannot read ({command}, HTTP {status}).' => 'DirectAdmin a donné une réponse que le plugin ne peut pas lire ({command}, HTTP {status}).',
    'DirectAdmin refused the request without a reason.' => 'DirectAdmin a refusé la demande sans en donner la raison.',
    'DirectAdmin refused the request: {reason}.' => 'DirectAdmin a refusé la demande : {reason}.',
    'PHP has no curl on this server.' => 'PHP n\'a pas l\'extension curl sur ce serveur.',
    'The ACME settings of the server certificate could not be changed.' => 'Les réglages ACME du certificat du serveur n\'ont pas pu être modifiés.',
    'The certificate authority gave a validation file the plugin does not accept.' => 'L\'autorité de certification a fourni un fichier de validation que le plugin n\'accepte pas.',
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
    'The validation folder of the server host name ({folder}) is not ready. Open AutoInstall SSL at the administrator level once, or let the next background run (five minutes) set it up again.' => 'Le dossier de validation du nom d\'hôte du serveur ({folder}) n\'est pas prêt. Ouvrez une fois AutoInstall SSL au niveau administrateur, ou laissez la prochaine exécution en arrière-plan (cinq minutes) le remettre en place.',
    'This domain pointer redirects to its domain, so the certificate authority cannot read a validation file on it. Choose a DNS record as the proof for this name.' => 'Ce pointeur de domaine redirige vers son domaine : l\'autorité de certification ne peut donc pas y lire de fichier de validation. Choisissez un enregistrement DNS comme preuve pour ce nom.',
    'under SSL Certificates, pasted together with its certificate (DirectAdmin takes no key on its own)' => 'dans Certificats SSL, collée avec son certificat (DirectAdmin n\'accepte pas de clé seule)',
    'DirectAdmin cannot get certificates from this ACME server. It works with the ACME servers of Sectigo, DigiCert, GlobalSign, Google, SSL.com, Actalis and ZeroSSL.' => 'DirectAdmin ne peut pas obtenir de certificats auprès de ce serveur ACME. Il fonctionne avec les serveurs ACME de Sectigo, DigiCert, GlobalSign, Google, SSL.com, Actalis et ZeroSSL.',
    'DirectAdmin did not take the change' => 'DirectAdmin n\'a pas accepté la modification',
    'A domain without a certificate gets one from the subscription in a few minutes; a domain that has a valid certificate switches when DirectAdmin renews it. Names that are not on the subscription are left out.' => 'Un domaine sans certificat en reçoit un de l\'abonnement en quelques minutes ; un domaine qui a un certificat valide passe à l\'abonnement lorsque DirectAdmin le renouvelle. Les noms qui ne figurent pas dans l\'abonnement sont laissés de côté.',
    'The certificate authority refused the last request. DirectAdmin tries again by itself; its SSL page shows the details.' => 'L\'autorité de certification a refusé la dernière demande. DirectAdmin réessaie de lui-même ; sa page SSL en donne le détail.',
    'DirectAdmin gets the certificates from the subscription for each domain and www, and for the domain\'s subdomains and pointers, which follow their domain. mail, ftp, pop and smtp names are left out. A domain switched off here goes back to DirectAdmin\'s own certificates.' => 'DirectAdmin obtient de l\'abonnement les certificats de chaque domaine et de son www, ainsi que de ses sous-domaines et pointeurs, qui suivent leur domaine. Les noms mail, ftp, pop et smtp sont laissés de côté. Un domaine désactivé ici revient aux certificats propres de DirectAdmin.',
    'Has a valid certificate from before. DirectAdmin takes it from the subscription at its next renewal, around {date}.' => 'A déjà un certificat valide. DirectAdmin le prendra dans l\'abonnement lors de son prochain renouvellement, vers le {date}.',
    'DirectAdmin did not answer for this domain. Reload the page in a minute.' => 'DirectAdmin n\'a pas répondu pour ce domaine. Rechargez la page dans une minute.',
];
