import assert from 'node:assert/strict';
import test from 'node:test';
import homePlanner, { homeMotion } from '../../resources/js/home.js';

test('the initial example sends five requests to each of three domains', () => {
    const planner = homePlanner();

    assert.equal(planner.requestsPerDomain, 5);
    assert.equal(planner.totalRequests, 15);
});

test('a partial final chunk still requires a request for every domain', () => {
    const planner = homePlanner();
    planner.links = 60;
    planner.chunkSize = 25;
    planner.domains = 5;

    assert.equal(planner.requestsPerDomain, 3);
    assert.equal(planner.totalRequests, 15);
});

test('increasing chunk size beyond the link count sends one request per domain', () => {
    const planner = homePlanner();
    planner.links = 10;
    planner.chunkSize = 50;
    planner.domains = 1;

    assert.equal(planner.requestsPerDomain, 1);
    assert.equal(planner.totalRequests, 1);
});

test('the largest example multiplies requests by all selected domains', () => {
    const planner = homePlanner();
    planner.links = 200;
    planner.chunkSize = 5;
    planner.domains = 20;

    assert.equal(planner.requestsPerDomain, 40);
    assert.equal(planner.totalRequests, 800);
});

test('reset restores the complete example after changing every control', () => {
    const planner = homePlanner();
    planner.links = 100;
    planner.domains = 10;
    planner.chunkSize = 25;
    assert.equal(planner.isDefault, false);

    planner.reset();

    assert.equal(planner.isDefault, true);
    assert.equal(planner.totalRequests, 15);
    assert.equal(planner.requestsPerDomain, 5);
});

function motionEnvironment(t, reduced = false) {
    const listeners = new Map();
    const media = {
        matches: reduced,
        addEventListener: (name, callback) => listeners.set(callback, name),
        removeEventListener: (name, callback) => listeners.delete(callback),
    };
    const previous = Object.getOwnPropertyDescriptor(globalThis, 'window');
    Object.defineProperty(globalThis, 'window', { configurable: true, writable: true, value: { matchMedia: () => media } });
    t.after(() => previous ? Object.defineProperty(globalThis, 'window', previous) : delete globalThis.window);
    const animations = [];
    const element = {
        animate() {
            const animation = { cancelled: false, cancel() { this.cancelled = true; } };
            animations.push(animation);
            return animation;
        },
    };
    return { media, listeners, animations, element };
}

test('planner motion cancels previous feedback and cleans up on removal', (t) => {
    const env = motionEnvironment(t);
    const planner = homePlanner();
    let update;
    planner.$watch = (name, callback) => { update = callback; };
    planner.$refs = { result: env.element, packet: env.element };
    planner.init();

    update();
    assert.equal(env.animations.length, 2);
    update();
    assert.equal(env.animations[0].cancelled, true);
    assert.equal(env.animations[1].cancelled, true);
    planner.destroy();
    assert.equal(env.animations.every((animation) => animation.cancelled), true);
    assert.equal(env.listeners.size, 0);
});

test('reduced motion prevents planner animation and cancels motion already running', (t) => {
    const env = motionEnvironment(t, true);
    const planner = homePlanner();
    planner.$watch = () => {};
    planner.$refs = { result: env.element, packet: env.element };
    planner.init();
    planner.feedback();
    assert.equal(env.animations.length, 0);

    env.media.matches = false;
    planner.feedback();
    assert.equal(env.animations.length, 2);
    env.media.matches = true;
    env.listeners.forEach((name, callback) => callback());
    assert.equal(env.animations.every((animation) => animation.cancelled), true);
    planner.destroy();
});

test('reveal enhancement stays harmless when IntersectionObserver is unavailable', (t) => {
    const env = motionEnvironment(t);
    const motion = homeMotion();

    motion.init();
    motion.destroy();

    assert.equal(env.animations.length, 0);
    assert.equal(env.listeners.size, 0);
});
