// npm-packlist, which `wp-scripts plugin-zip` uses, always adds README.md (the developer readme) whatever `files` says.
// This takes it out of the finished zip; readme.txt, the one WordPress.org reads, stays.
const AdmZip = require( 'adm-zip' );

const file = process.argv[ 2 ];
const zip = new AdmZip( file );
const readmes = zip
	.getEntries()
	.map( ( entry ) => entry.entryName )
	.filter( ( name ) => /(^|\/)readme\.md$/i.test( name ) );

readmes.forEach( ( name ) => zip.deleteFile( name ) );
zip.writeZip( file );
process.stdout.write(
	`Removed from ${ file }: ${ readmes.join( ', ' ) || 'nothing' }\n`
);
