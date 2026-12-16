import {add} from '../src/example';

describe('local_ci ESM example', () => {
    it('adds two numbers', () => {
        expect(add(2, 3)).toBe(5);
    });
});
