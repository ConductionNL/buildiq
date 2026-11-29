// SPDX-License-Identifier: EUPL-1.2
const path = require("path");
const fs = require("fs");
const webpack = require("webpack");
const webpackConfig = require("@nextcloud/webpack-vue-config");
const { VueLoaderPlugin } = require("vue-loader");
const NodePolyfillPlugin = require("node-polyfill-webpack-plugin");

const buildMode = process.env.NODE_ENV;
const isDev = buildMode === "development";
webpackConfig.devtool = isDev ? "cheap-source-map" : "source-map";

webpackConfig.stats = {
	colors: true,
	modules: false,
};

const appId = "app-template";
webpackConfig.entry = {
	main: {
		import: path.join(__dirname, "src", "main.js"),
		filename: appId + "-main.js",
	},
	adminSettings: {
		import: path.join(__dirname, "src", "settings.js"),
		filename: appId + "-settings.js",
	},
};

// Use local source when available (monorepo dev), otherwise fall back to npm package
const localLib = path.resolve(__dirname, "../nextcloud-vue/src");
const useLocalLib = fs.existsSync(localLib);

webpackConfig.resolve = {
	extensions: [".vue", ".js", ".mjs"],
	modules: [path.resolve(__dirname, "node_modules"), "node_modules"],
	alias: {
		"@": path.resolve(__dirname, "src"),
		...(useLocalLib ? { "@conduction/nextcloud-vue": localLib } : {}),
		// Deduplicate shared packages so the library uses the same instances
		// as the app (prevents dual-Pinia / dual-Vue / dual-router bugs).
		vue$: path.resolve(__dirname, "node_modules/vue"),
		pinia$: path.resolve(__dirname, "node_modules/pinia"),
		"vue-router$": path.resolve(
			__dirname,
			"node_modules/vue-router/dist/vue-router.mjs",
		),
		"@nextcloud/vue$": path.resolve(
			__dirname,
			"node_modules/@nextcloud/vue/dist/index.mjs",
		),
		"@nextcloud/dialogs$": path.resolve(
			__dirname,
			"node_modules/@nextcloud/dialogs/dist/index.mjs",
		),
	},
	extensionAlias: {
		".js": [".js", ".cjs"],
	},
};

webpackConfig.module = {
	rules: [
		{
			test: /\.vue$/,
			loader: "vue-loader",
		},
		{
			test: /\.m?js$/,
			resolve: { fullySpecified: false },
		},
		{
			test: /\.css$/,
			use: ["style-loader", "css-loader"],
		},
	],
};

webpackConfig.plugins = [
	new VueLoaderPlugin(),
	new webpack.DefinePlugin({ appName: JSON.stringify(appId) }),
	new webpack.DefinePlugin({
		appVersion: JSON.stringify(process.env.npm_package_version),
	}),
	new webpack.DefinePlugin({
		__VUE_OPTIONS_API__: true,
		__VUE_PROD_DEVTOOLS__: false,
		__VUE_PROD_HYDRATION_MISMATCH_DETAILS__: false,
	}),
	// The library and @nextcloud packages reach for Node's `process`.
	new NodePolyfillPlugin({ additionalAliases: ["process"] }),
];

// Webpack 5 no longer polyfills Node core modules; the library's bundled
// @nextcloud/dialogs chunk reaches for `path`.
webpackConfig.resolve.fallback = {
	...(webpackConfig.resolve.fallback || {}),
	path: require.resolve("path-browserify"),
};

webpackConfig.output = {
	...webpackConfig.output,
	publicPath: "auto",
};

module.exports = webpackConfig;
