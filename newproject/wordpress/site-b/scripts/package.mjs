import {cpSync,rmSync,mkdirSync} from 'node:fs';
rmSync('theme/site-b/build',{recursive:true,force:true});
mkdirSync('theme/site-b/build',{recursive:true});
cpSync('dist','theme/site-b/build',{recursive:true});
console.log('Installable WordPress theme updated: theme/site-b');
