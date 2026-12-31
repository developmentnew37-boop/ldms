export default function homePlanner() {
    let motion;
    let animations = [];
    const stopAnimations = () => {
        animations.forEach((animation) => animation.cancel());
        animations = [];
    };

    return {
        links: 50,
        domains: 3,
        chunkSize: 10,

        init() {
            motion = window.matchMedia('(prefers-reduced-motion: reduce)');
            motion.addEventListener('change', stopAnimations);
            this.$watch('totalRequests', () => this.feedback());
        },

        get isDefault() {
            return this.links === 50 && this.domains === 3 && this.chunkSize === 10;
        },

        reset() {
            this.links = 50;
            this.domains = 3;
            this.chunkSize = 10;
        },

        feedback() {
            stopAnimations();
            if (motion?.matches || !this.$refs?.result?.animate) {
                return;
            }
            animations.push(this.$refs.result.animate([
                { opacity: 0.65, transform: 'translateY(3px)' },
                { opacity: 1, transform: 'translateY(0)' },
            ], { duration: 220, easing: 'ease-out' }));
            if (this.$refs.packet?.animate) {
                animations.push(this.$refs.packet.animate([
                    { left: '0%', opacity: 0 },
                    { opacity: 1, offset: 0.2 },
                    { opacity: 1, offset: 0.8 },
                    { left: '100%', opacity: 0 },
                ], { duration: 500, easing: 'ease-in-out' }));
            }
        },

        destroy() {
            stopAnimations();
            motion?.removeEventListener('change', stopAnimations);
        },

        get requestsPerDomain() {
            return Math.ceil(this.links / this.chunkSize);
        },

        get totalRequests() {
            return this.requestsPerDomain * this.domains;
        },
    };
}

export function homeMotion() {
    let observer;
    let motion;
    const animations = new Set();
    const stopAnimations = () => {
        animations.forEach((animation) => animation.cancel());
        animations.clear();
    };

    return {
        init() {
            motion = window.matchMedia('(prefers-reduced-motion: reduce)');
            motion.addEventListener('change', stopAnimations);
            if (!('IntersectionObserver' in window)) {
                return;
            }
            observer = new window.IntersectionObserver((entries) => {
                entries.forEach(({ target, isIntersecting }) => {
                    if (!isIntersecting) {
                        return;
                    }
                    observer.unobserve(target);
                    if (motion.matches || !target.animate || target.contains(document.activeElement)) {
                        return;
                    }
                    const animation = target.animate([
                        { opacity: 0.3, transform: 'translateY(14px)' },
                        { opacity: 1, transform: 'translateY(0)' },
                    ], { duration: 500, easing: 'cubic-bezier(.22, 1, .36, 1)' });
                    animations.add(animation);
                    animation.onfinish = () => animations.delete(animation);
                });
            }, { threshold: 0.12 });
            this.$el.querySelectorAll('[data-home-reveal]').forEach((element) => observer.observe(element));
        },

        destroy() {
            observer?.disconnect();
            stopAnimations();
            motion?.removeEventListener('change', stopAnimations);
        },
    };
}
