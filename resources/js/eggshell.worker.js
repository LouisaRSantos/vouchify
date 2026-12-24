// builds the egg's shape away from the page (shell3d.js); the numbers are handed over, not copied
import { eggshell } from './eggshell.js';

const shape = eggshell();
postMessage(shape, shape.flatMap((s) => [s.pos.buffer, s.nor.buffer, s.col.buffer]));
